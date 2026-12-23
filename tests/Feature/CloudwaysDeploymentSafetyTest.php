<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CloudwaysDeploymentSafetyTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/cloudways-deploy-test-'.bin2hex(random_bytes(8));
        foreach (['app/storage/framework', 'app/app', 'state/incoming-test/app', 'state/incoming-test/database/migrations', 'bin'] as $path) {
            mkdir($this->directory.'/'.$path, 0700, true);
        }
        file_put_contents($this->directory.'/app/app/version', 'old version');
        file_put_contents($this->directory.'/state/incoming-test/app/version', 'new version');
        file_put_contents($this->directory.'/state/baseline.sha256', hash('sha256', 'old version')."  app/version\n");
        file_put_contents($this->directory.'/state/incoming-test/.deploy-manifest.sha256', hash('sha256', 'new version')."  app/version\n");
        foreach (['2026_12_23_101622_add_salesforce_status_to_projects_table', '2026_12_23_110635_add_business_units_to_users_and_projects'] as $migration) {
            copy(base_path('database/migrations/'.$migration.'.php'), $this->directory.'/state/incoming-test/database/migrations/'.$migration.'.php');
        }

        $script = file_get_contents(base_path('scripts/deploy-cloudways.sh'));
        $script = str_replace(['app="$HOME/luxquote/public_html"', 'state="$HOME/luxquote/private_html/github-deploy"', 'php=/usr/bin/php8.5'], [
            'app='.escapeshellarg($this->directory.'/app'),
            'state='.escapeshellarg($this->directory.'/state'),
            'php='.escapeshellarg($this->directory.'/bin/php'),
        ], $script);
        file_put_contents($this->directory.'/deploy.sh', $script);
        file_put_contents($this->directory.'/bin/php', <<<'SH'
#!/usr/bin/env bash
set -eu
if [ "$1" = '-r' ]; then
    if [[ "$2" == *getMigrationFiles* ]]; then
        printf '%s' "$FAKE_PENDING"
    else
        echo dump >> "$FAKE_LOG"
        if [ "$FAKE_DUMP_FAIL" = '1' ]; then exit 1; fi
        printf 'test database dump' > "$FAKE_DUMP"
        printf '%s' "$FAKE_DUMP"
    fi
else
    printf '%s\n' "$*" >> "$FAKE_LOG"
    if [ "${2:-}" = migrate ] && [ "$FAKE_MIGRATION_FAIL" = 1 ]; then exit 1; fi
fi
SH);
        file_put_contents($this->directory.'/bin/rsync', "#!/usr/bin/env bash\necho rsync >> \"\$FAKE_LOG\"\nprintf code > \"\$FAKE_APP/newfile\"\n");
        chmod($this->directory.'/bin/php', 0700);
        chmod($this->directory.'/bin/rsync', 0700);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_deployment_backs_up_before_copying_files_and_running_reviewed_migrations(): void
    {
        $pending = "2026_12_23_101622_add_salesforce_status_to_projects_table\n2026_12_23_110635_add_business_units_to_users_and_projects";
        $process = $this->deploy($pending);
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $log = file_get_contents($this->directory.'/commands.log');
        $this->assertLessThan(strpos($log, 'rsync'), strpos($log, 'dump'));
        $this->assertLessThan(strpos($log, 'artisan migrate'), strpos($log, 'rsync'));
        $backups = glob($this->directory.'/state/backups/*/database.sql.gz');
        $this->assertCount(1, $backups);
        $this->assertSame('test database dump', gzdecode(file_get_contents($backups[0])));
        $this->assertSame(0600, fileperms($backups[0]) & 0777);
        $this->assertNotSame(0, fileperms($this->directory.'/app/newfile') & 0040);
    }

    public function test_deployment_stops_before_copying_files_when_backup_fails(): void
    {
        $process = $this->deploy('', true);
        $this->assertFalse($process->isSuccessful());
        $log = file_get_contents($this->directory.'/commands.log');
        $this->assertStringContainsString('artisan up', $log);
        $this->assertStringNotContainsString('rsync', $log);
        $this->assertStringNotContainsString('artisan migrate', $log);
    }

    public function test_modified_reviewed_migration_is_rejected(): void
    {
        file_put_contents($this->directory.'/state/incoming-test/database/migrations/2026_12_23_101622_add_salesforce_status_to_projects_table.php', 'changed');
        $process = $this->deploy('2026_12_23_101622_add_salesforce_status_to_projects_table');
        $this->assertFalse($process->isSuccessful());
        $this->assertStringContainsString('differs from the approved version', $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->directory.'/commands.log');
    }

    public function test_migration_failure_keeps_maintenance_and_backup_for_investigation(): void
    {
        $process = $this->deploy('2026_12_23_101622_add_salesforce_status_to_projects_table', migrationFails: true);
        $this->assertFalse($process->isSuccessful());
        $this->assertStringContainsString('maintenance remains enabled', $process->getErrorOutput());
        $this->assertStringNotContainsString('artisan up', file_get_contents($this->directory.'/commands.log'));
        $this->assertCount(1, glob($this->directory.'/state/backups/*/database.sql.gz'));
    }

    public function test_unreviewed_migrations_stop_deployment_before_changes(): void
    {
        $process = $this->deploy('2026_12_24_unknown_migration');
        $this->assertFalse($process->isSuccessful());
        $this->assertStringContainsString('unreviewed pending migration', $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->directory.'/commands.log');
    }

    private function deploy(string $pending, bool $dumpFails = false, bool $migrationFails = false): Process
    {
        $process = new Process(['bash', $this->directory.'/deploy.sh', $this->directory.'/state/incoming-test', str_repeat('a', 40)], null, [
            'PATH' => $this->directory.'/bin:'.getenv('PATH'),
            'FAKE_PENDING' => $pending,
            'FAKE_DUMP_FAIL' => $dumpFails ? '1' : '0',
            'FAKE_MIGRATION_FAIL' => $migrationFails ? '1' : '0',
            'FAKE_DUMP' => $this->directory.'/dump.sql',
            'FAKE_APP' => $this->directory.'/app',
            'FAKE_LOG' => $this->directory.'/commands.log',
        ]);
        $process->run();

        return $process;
    }
}
