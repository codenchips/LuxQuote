<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SalesforceProjectStatusSync
{
    public function __construct(private readonly SalesforceService $salesforce, private readonly SalesforceEnvironment $environment) {}

    public function sync(): int
    {
        $environment = $this->environment->current();
        $updated = 0;

        Project::query()
            ->where('salesforce_project', true)
            ->whereNotNull('salesforce_id')
            ->select(['id', 'salesforce_id'])
            ->orderBy('id')
            ->chunkById(100, function (Collection $projects) use ($environment, &$updated): void {
                $ids = $projects->pluck('salesforce_id')
                    ->filter(fn (mixed $id): bool => is_string($id) && (bool) preg_match('/^006[A-Za-z0-9]{12}(?:[A-Za-z0-9]{3})?$/', $id))
                    ->unique()->values()->all();
                if ($ids === []) {
                    return;
                }

                $statuses = $this->salesforce->getOpportunityStatuses($ids);
                if ($statuses === null) {
                    throw new RuntimeException('Salesforce status lookup failed. Previously stored values are kept for projects not refreshed.');
                }

                $checkedAt = now()->toIso8601String();
                DB::transaction(function () use ($projects, $environment, $statuses, $checkedAt, &$updated): void {
                    foreach ($projects as $project) {
                        $status = $statuses[$project->salesforce_id] ?? null;
                        if ($status === null) {
                            continue;
                        }
                        $current = Project::query()->lockForUpdate()->find($project->id);
                        if ($current === null || ! $current->salesforce_project || $current->salesforce_id !== $project->salesforce_id) {
                            continue;
                        }
                        $allStatuses = $current->salesforce_status ?? [];
                        $allStatuses[$environment] = $status + ['checked_at' => $checkedAt];
                        DB::table('projects')->where('id', $current->id)->update(['salesforce_status' => json_encode($allStatuses, JSON_THROW_ON_ERROR)]);
                        $updated++;
                    }
                });
            });

        return $updated;
    }
}
