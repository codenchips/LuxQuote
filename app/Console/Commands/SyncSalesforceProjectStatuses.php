<?php

namespace App\Console\Commands;

use App\Services\SalesforceProjectStatusSync;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('app:sync-salesforce-project-statuses')]
#[Description('Refresh linked project status flags from Salesforce without changing project details.')]
class SyncSalesforceProjectStatuses extends Command
{
    public function handle(SalesforceProjectStatusSync $sync): int
    {
        try {
            $count = $sync->sync();
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Salesforce project status refresh failed. Previously stored values are kept for projects not refreshed.');

            return self::FAILURE;
        }

        $this->info("Refreshed Salesforce status for {$count} project(s).");

        return self::SUCCESS;
    }
}
