<?php

namespace Tests\Feature;

use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Project;
use App\Models\User;
use App\Services\SalesforceEnvironment;
use App\Services\SalesforceProjectStatusSync;
use App\Services\SalesforceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class SalesforceProjectStatusSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_batches_projects_and_preserves_local_details_and_other_environment(): void
    {
        $user = User::factory()->admin()->create();
        $first = Project::factory()->for($user)->create([
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
            'name' => 'Local project name',
            'salesforce_status' => ['sandbox' => ['id' => '006000000000001AAA', 'won' => false]],
        ]);
        $second = Project::factory()->for($user)->create(['salesforce_project' => true, 'salesforce_id' => '006000000000002AAA']);
        $beforeEdit = $first->last_edited_at;
        $salesforce = $this->mock(SalesforceService::class);
        $salesforce->shouldReceive('getOpportunityStatuses')->once()->with(['006000000000001AAA', '006000000000002AAA'])->andReturn([
            '006000000000001AAA' => ['id' => '006000000000001AAA', 'won' => true, 'closed' => true, 'stage' => 'Closed Won'],
            '006000000000002AAA' => ['id' => '006000000000002AAA', 'won' => false, 'closed' => false, 'stage' => 'Open'],
        ]);

        $this->assertSame(2, app(SalesforceProjectStatusSync::class)->sync());
        $first->refresh();
        $this->assertTrue($first->salesforce_status['live']['won']);
        $this->assertFalse($first->salesforce_status['sandbox']['won']);
        $this->assertSame('Local project name', $first->name);
        $this->assertEquals($beforeEdit, $first->last_edited_at);
        $this->assertFalse($second->fresh()->salesforce_status['live']['closed']);
    }

    public function test_more_than_one_hundred_projects_are_fetched_in_separate_batches(): void
    {
        for ($index = 1; $index <= 101; $index++) {
            Project::factory()->create([
                'salesforce_project' => true,
                'salesforce_id' => '006'.str_pad((string) $index, 12, '0', STR_PAD_LEFT),
            ]);
        }

        $batchSizes = [];
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityStatuses')->twice()
            ->andReturnUsing(function (array $ids) use (&$batchSizes): array {
                $batchSizes[] = count($ids);

                return [];
            });

        $this->assertSame(0, app(SalesforceProjectStatusSync::class)->sync());
        $this->assertSame([100, 1], $batchSizes);
    }

    public function test_failed_or_missing_salesforce_results_preserve_previous_values(): void
    {
        $project = Project::factory()->create(['salesforce_project' => true, 'salesforce_id' => '006000000000001AAA', 'salesforce_status' => ['live' => ['id' => '006000000000001AAA', 'won' => true]]]);
        $salesforce = $this->mock(SalesforceService::class);
        $salesforce->shouldReceive('getOpportunityStatuses')->once()->andReturn(null);
        try {
            app(SalesforceProjectStatusSync::class)->sync();
            $this->fail('A failed Salesforce lookup should stop the sync.');
        } catch (RuntimeException $exception) {
            $this->assertTrue($project->fresh()->salesforce_status['live']['won']);
        }
    }

    public function test_statuses_are_isolated_by_environment_and_linked_opportunity(): void
    {
        $project = Project::factory()->create(['salesforce_project' => true, 'salesforce_id' => '006000000000001AAA', 'salesforce_status' => [
            'live' => ['id' => '006000000000001AAA', 'won' => true],
            'sandbox' => ['id' => '006000000000002AAA', 'won' => true],
        ]]);
        $this->assertTrue($project->currentSalesforceStatus()['won']);
        $environment = $this->mock(SalesforceEnvironment::class);
        $environment->shouldReceive('current')->andReturn('sandbox');
        $this->assertNull($project->currentSalesforceStatus());
    }

    public function test_project_list_uses_a_green_outline_icon_for_a_won_project(): void
    {
        $user = User::factory()->admin()->create();
        $project = Project::factory()->for($user)->create(['salesforce_project' => true, 'salesforce_id' => '006000000000001AAA', 'salesforce_status' => [
            'live' => ['id' => '006000000000001AAA', 'won' => true, 'closed' => true, 'stage' => 'Closed Won'],
        ]]);
        $this->actingAs($user);
        $component = Livewire::test(ListProjects::class);
        $column = $component->instance()->getTable()->getColumn('salesforce_project')->record($project);
        $this->assertSame('heroicon-o-cloud', $column->getIcon(true));
        $this->assertSame('success', $column->getColor(true));

        $project->salesforce_status = ['live' => ['id' => '006000000000001AAA', 'won' => false, 'closed' => false, 'stage' => 'Open']];
        $this->assertSame('heroicon-o-cloud', $column->getIcon(true));
        $this->assertSame('info', $column->getColor(true));
    }

    public function test_missing_salesforce_record_does_not_clear_a_known_status(): void
    {
        $project = Project::factory()->create(['salesforce_project' => true, 'salesforce_id' => '006000000000001AAA', 'salesforce_status' => ['live' => ['id' => '006000000000001AAA', 'won' => true]]]);
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityStatuses')->once()->andReturn([]);
        $this->assertSame(0, app(SalesforceProjectStatusSync::class)->sync());
        $this->assertTrue($project->fresh()->salesforce_status['live']['won']);
    }

    public function test_salesforce_status_query_includes_won_and_closed_records(): void
    {
        config(['services.salesforce.url' => 'https://salesforce.test', 'services.salesforce.client_id' => 'status-test', 'services.salesforce.client_secret' => 'test']);
        Http::fake(fn (Request $request) => str_contains($request->url(), '/oauth2/token')
            ? Http::response(['access_token' => 'test', 'instance_url' => 'https://salesforce.test'])
            : Http::response(['done' => true, 'records' => [['Id' => '006000000000001AAA', 'IsWon' => true, 'IsClosed' => true, 'StageName' => 'Closed Won']]]));

        $result = app(SalesforceService::class)->getOpportunityStatuses(['006000000000001AAA']);
        $this->assertTrue($result['006000000000001AAA']['won']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/query/')
            && str_contains($request['q'], 'IsWon') && ! str_contains($request['q'], 'IsWon = false'));
    }
}
