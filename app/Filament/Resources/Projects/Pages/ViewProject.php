<?php

namespace App\Filament\Resources\Projects\Pages;

use App\Enums\ProjectLineType;
use App\Enums\ProjectRevisionStatus;
use App\Enums\ProjectStatus;
use App\Filament\Resources\Projects\Pages\Concerns\HasProjectSubNav;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Resources\Projects\Schemas\ProjectForm;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\Project;
use App\Models\ProjectArea;
use App\Models\ProjectLine;
use App\Models\ProjectLock;
use App\Models\ProjectPresence;
use App\Models\ProjectRevision;
use App\Models\ProjectTender;
use App\Services\ProjectCoverUpdater;
use App\Services\SalesforcePushControl;
use App\Services\SalesforceService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Throwable;

class ViewProject extends ViewRecord
{
    use HasProjectSubNav;

    private const ApprovedRevisionLockedMessage = 'This project revision is approved.  To make changes you must create a new revision.';

    private const LineStatusPending = 'Pending';

    private const LineStatusPriced = 'Priced';

    private const LineStatusUnpriced = 'Unpriced';

    private const PasteModeMisos = 'misos';

    private const PasteModeTechnical = 'technical';

    private const VisibleTabDelimiter = '→';

    private const TenderAccountPageSize = 12;

    private const ProjectLockInactivityMinutes = 15;

    private const MaxProjectLinePrice = 99999999.99;

    private const MaxUnsignedInteger = 4294967295;

    protected static string $resource = ProjectResource::class;

    protected string $view = 'filament.resources.projects.pages.view-project';

    public string $newAreaName = '';

    // ── Revision state ───────────────────────────────────────────────────────

    public ?int $viewingRevisionId = null;

    public bool $revisionsModalOpen = false;

    // ── Tender state ─────────────────────────────────────────────────────────

    public bool $tendersModalOpen = false;

    public bool $tenderAccountPickerOpen = false;

    public string $tenderAccountSearch = '';

    public int $tenderAccountPage = 1;

    /** @var array<string, array{name: string, billing_street: string|null, billing_city: string|null, billing_state: string|null, billing_postal_code: string|null, phone: string|null, cef_region: string|null}> */
    public array $tenderAccountSelections = [];

    public ?string $tenderAccountSearchError = null;

    // ── Product picker state ─────────────────────────────────────────────────

    public bool $productPickerOpen = false;

    public ?int $productPickerAreaId = null;

    public string $productSearch = '';

    public string $productSiteFilter = '';

    public string $productTypeFilter = '';

    public int $productPage = 1;

    /** @var array<int, array{qty: int}> */
    public array $productSelections = [];

    // ── Paste products state ─────────────────────────────────────────────────

    public bool $pasteProductsModalOpen = false;

    public ?int $pasteProductsAreaId = null;

    public string $pastedProductData = '';

    public ?string $pasteProductsError = null;

    public string $pasteProductsMode = self::PasteModeMisos;

    public bool $pasteAcrossAllAreas = true;

    public bool $showLineCovers = false;

    public bool $pricingMode = false;

    /** @var array<int, array{field: string, direction: string}> */
    public array $areaLineSorts = [];

    public ?string $pricingSortField = null;

    public string $pricingSortDirection = 'asc';

    public bool $projectLockAutoReleased = false;

    private bool $projectValueChangedDuringDetailsSave = false;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->viewingRevisionId = $this->record->active_revision_id;
        $this->heartbeat();
    }

    // ── Concurrent-editing presence ───────────────────────────────────────────

    public function heartbeat(): void
    {
        $this->syncProjectLock();

        ProjectPresence::upsert(
            [[
                'project_id' => $this->record->id,
                'user_id' => auth()->id(),
                'last_seen_at' => now(),
            ]],
            ['project_id', 'user_id'],
            ['last_seen_at'],
        );

        // Purge stale presences globally (older than 90 seconds)
        ProjectPresence::where('last_seen_at', '<', now()->subSeconds(90))->delete();
    }

    public function touchProjectLockActivity(): void
    {
        if ($this->projectLockAutoReleased) {
            return;
        }

        $this->syncProjectLock(updateActivity: true);
    }

    public function refreshProjectLock(): void
    {
        if (! $this->projectLockAutoReleased) {
            $this->syncProjectLock();
        }
    }

    public function releaseProjectLock(): void
    {
        ProjectLock::query()
            ->where('project_id', $this->record->id)
            ->where('user_id', auth()->id())
            ->delete();

        ProjectPresence::query()
            ->where('project_id', $this->record->id)
            ->where('user_id', auth()->id())
            ->delete();
    }

    private function syncProjectLock(bool $updateActivity = false): void
    {
        $userId = auth()->id();

        if ($userId === null) {
            return;
        }

        DB::transaction(function () use ($updateActivity, $userId): void {
            Project::query()
                ->whereKey($this->record->id)
                ->lockForUpdate()
                ->first();

            $lock = ProjectLock::query()
                ->where('project_id', $this->record->id)
                ->lockForUpdate()
                ->first();

            if ($lock !== null && $this->projectLockIsExpired($lock)) {
                if ((int) $lock->user_id === (int) $userId) {
                    $this->projectLockAutoReleased = true;
                }

                $lock->delete();
                $lock = null;
            }

            if ($lock === null) {
                if ($this->projectLockAutoReleased) {
                    return;
                }

                ProjectLock::create([
                    'project_id' => $this->record->id,
                    'user_id' => $userId,
                    'locked_at' => now(),
                    'last_activity_at' => now(),
                ]);

                return;
            }

            if ((int) $lock->user_id === (int) $userId && $updateActivity) {
                $lock->update(['last_activity_at' => now()]);
            }
        });
    }

    private function projectLockIsExpired(ProjectLock $lock): bool
    {
        return $lock->last_activity_at?->lt(now()->subMinutes(self::ProjectLockInactivityMinutes)) ?? true;
    }

    private function activeProjectLock(): ?ProjectLock
    {
        return ProjectLock::query()
            ->where('project_id', $this->record->id)
            ->where('last_activity_at', '>=', now()->subMinutes(self::ProjectLockInactivityMinutes))
            ->with('user:id,name,email')
            ->first();
    }

    public function projectLockedByAnother(): bool
    {
        $lock = $this->activeProjectLock();

        return $lock !== null && (int) $lock->user_id !== (int) auth()->id();
    }

    public function projectEditLocked(): bool
    {
        return $this->projectLockAutoReleased || $this->projectLockedByAnother();
    }

    public function projectLockOwnerName(): ?string
    {
        $lock = $this->activeProjectLock();

        if ($lock === null || (int) $lock->user_id === (int) auth()->id()) {
            return null;
        }

        return $lock->user?->name ?? $lock->user?->email;
    }

    public function projectLockInactivityMinutes(): int
    {
        return self::ProjectLockInactivityMinutes;
    }

    #[Computed]
    public function concurrentEditors(): Collection
    {
        return ProjectPresence::where('project_id', $this->record->id)
            ->where('user_id', '!=', auth()->id())
            ->where('last_seen_at', '>=', now()->subSeconds(90))
            ->with('user')
            ->get()
            ->map(fn (ProjectPresence $p) => $p->user)
            ->filter()
            ->values();
    }

    public function getTitle(): string
    {
        return $this->record->name;
    }

    public function getSubheading(): string|HtmlString|null
    {
        $parts = array_filter([
            $this->record->customer_name,
            $this->record->contractor,
            $this->record->site_location,
        ]);

        if ($this->viewingRevisionId) {
            $revNum = ProjectRevision::find($this->viewingRevisionId)?->revision_number;
            if ($revNum !== null) {
                $parts[] = $this->projectRevisionLabelWithOwner($revNum);
            }
        } elseif ($ownerName = $this->projectOwnerNameForHeader()) {
            $parts[] = "({$ownerName})";
        }

        $html = collect($parts)
            ->map(fn (string $part): string => e($part))
            ->implode(' &middot; ');

        if ($this->isViewingRevisionValidated) {
            $html .= ' &middot; <span class="inline-flex items-center rounded-md bg-emerald-500 px-2 py-0.5 text-xs font-bold uppercase tracking-wide text-emerald-950 ring-1 ring-emerald-300 shadow-sm shadow-emerald-500/30">Approved - locked</span>';
        }

        return new HtmlString($html);
    }

    protected function getHeaderActions(): array
    {
        return [
            ProjectCoverUpdater::configureConfirmation(EditAction::make('editProject'))
                ->record($this->record)
                ->form(fn (Schema $schema): Schema => ProjectForm::configure($schema, $this->projectEditLocked()))
                ->slideOver()
                ->label('Details')
                ->icon('heroicon-o-pencil')
                ->color('gray')
                ->tooltip(fn (): string => match (true) {
                    $this->projectEditLocked() => 'View project details',
                    $this->isViewingRevisionValidated => 'View project details',
                    default => 'Edit project details',
                })
                ->visible(fn (): bool => $this->canEditProjectDetails())
                ->modalSubmitAction(fn (Action $action): Action|false => ($this->isViewingRevisionValidated || $this->projectEditLocked()) ? false : $action)
                ->modalCancelActionLabel(fn (): string => ($this->isViewingRevisionValidated || $this->projectEditLocked()) ? 'Close' : 'Cancel')
                ->using(function (Project $record, array $data, array $arguments): void {
                    abort_if(ProjectForm::projectDetailsAreReadOnly($record), 403, 'Approved revisions are locked against editing.');
                    abort_if($this->projectEditLocked(), 403, 'This project is currently locked for editing.');

                    $data = ProjectForm::normaliseVisibilityData($data, $record);
                    $this->projectValueChangedDuringDetailsSave = array_key_exists('value', $data)
                        && $this->amountsDiffer($record->value, $data['value']);

                    app(ProjectCoverUpdater::class)->save($record, $data, (bool) ($arguments['cover_confirmed'] ?? false), (bool) ($arguments['include_cover_overrides'] ?? false));
                })
                ->after(fn () => $this->afterProjectDetailsSaved()),

            Action::make('manageTenders')
                ->label('Tenders')
                ->icon('heroicon-o-briefcase')
                ->color('gray')
                ->action(fn () => $this->openTendersModal()),

            Action::make('manageRevisions')
                ->label('Revisions')
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->action(fn () => $this->revisionsModalOpen = true),

            Action::make('manageAreas')
                ->label('Areas')
                ->icon(Heroicon::OutlinedMapPin)
                ->color('gray')
                ->visible(fn (): bool => $this->canEditLines())
                ->tooltip(fn (): string => match (true) {
                    $this->projectEditLocked() => 'Areas are read-only while another user has the edit lock',
                    $this->isViewingRevisionValidated => 'Areas are locked on approved revisions',
                    default => 'Manage areas',
                })
                ->modalHeading('Manage Areas')
                ->modalDescription('Define the rooms, floors, and areas for this project.')
                ->modalContent(fn (): View => view(
                    'filament.resources.projects.pages.areas-modal-content',
                    [
                        'areas' => $this->getAreas(),
                        'readOnly' => $this->isViewingRevisionValidated || $this->projectEditLocked(),
                    ],
                ))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close'),

            Action::make('togglePricingMode')
                ->label(fn (): string => $this->pricingMode ? 'Area mode' : 'Pricing mode')
                ->icon('heroicon-o-currency-pound')
                ->color('gray')
                ->visible(fn (): bool => $this->canViewPrices())
                ->action(fn () => $this->togglePricingMode()),

            Action::make('toggleDesignComplete')
                ->label('Design Complete')
                ->icon(fn (): string => $this->record->status === ProjectStatus::DesignComplete
                    ? 'heroicon-o-check-badge'
                    : 'heroicon-o-check-circle')
                ->color(fn (): string => $this->record->status === ProjectStatus::DesignComplete ? 'success' : 'gray')
                ->visible(fn (): bool => $this->canMarkDesignComplete())
                ->tooltip(fn (): string => $this->record->status === ProjectStatus::DesignComplete
                    ? 'Toggle Design Complete off'
                    : 'Mark this project as Design Complete')
                ->action(fn () => $this->toggleDesignComplete()),

        ];
    }

    public function getAreas(): Collection
    {
        return ProjectArea::where('project_revision_id', $this->viewingRevisionId)
            ->where('project_id', $this->record->id)
            ->with(['lines' => fn ($q) => $q->orderBy('sort_order')])
            ->orderBy('sort_order')
            ->get();
    }

    public function togglePricingMode(): void
    {
        abort_unless($this->canViewPrices(), 403);

        $this->pricingMode = ! $this->pricingMode;
    }

    public function getPricingGroups(): \Illuminate\Support\Collection
    {
        abort_unless($this->canViewPrices(), 403);

        $groups = $this->getAreas()
            ->flatMap(fn (ProjectArea $area) => $area->lines)
            ->groupBy(fn (ProjectLine $line): string => $this->pricingGroupKey($line));

        if (! in_array($this->pricingSortField, ['code', 'description'], true)) {
            return $groups;
        }

        return $groups->sortBy(function ($lines): string {
            if ($this->pricingSortField === 'description' && $lines->pluck('description')->unique()->count() > 1) {
                return 'Mixed descriptions';
            }

            return (string) $lines->first()->getAttribute($this->pricingSortField);
        }, SORT_NATURAL | SORT_FLAG_CASE, $this->pricingSortDirection === 'desc');
    }

    /** @return array<int, string|null> */
    public function getPricingRrpByLineId(): array
    {
        abort_unless($this->canViewPrices(), 403);

        $lines = $this->getAreas()->flatMap(fn (ProjectArea $area) => $area->lines);
        $codes = $lines->pluck('code')->filter(fn ($code): bool => filled($code))
            ->flatMap(fn (string $code): array => [trim($code), strtoupper(trim($code))])
            ->unique()->values();

        $products = Product::query()->whereIn('sku', $codes)->get(['sku', 'price'])
            ->keyBy(fn (Product $product): string => strtoupper(trim($product->sku)));

        return $lines->mapWithKeys(fn (ProjectLine $line): array => [
            $line->id => filled($line->code) ? $products->get(strtoupper(trim($line->code)))?->price : null,
        ])->all();
    }

    public function toggleAreaLineSort(int $areaId, string $field): void
    {
        abort_unless(in_array($field, ['code', 'description'], true), 404);
        $this->findAreaInViewingRevision($areaId);

        $current = $this->areaLineSorts[$areaId] ?? null;
        if (($current['field'] ?? null) !== $field) {
            $this->areaLineSorts[$areaId] = ['field' => $field, 'direction' => 'asc'];
        } elseif ($current['direction'] === 'asc') {
            $this->areaLineSorts[$areaId]['direction'] = 'desc';
        } else {
            unset($this->areaLineSorts[$areaId]);
        }
    }

    public function togglePricingSort(string $field): void
    {
        abort_unless($this->canViewPrices(), 403);
        abort_unless(in_array($field, ['code', 'description'], true), 404);

        if ($this->pricingSortField !== $field) {
            $this->pricingSortField = $field;
            $this->pricingSortDirection = 'asc';
        } elseif ($this->pricingSortDirection === 'asc') {
            $this->pricingSortDirection = 'desc';
        } else {
            $this->pricingSortField = null;
            $this->pricingSortDirection = 'asc';
        }
    }

    public function sortedAreaLines(ProjectArea $area): Collection
    {
        abort_unless($area->project_id === $this->record->id && $area->project_revision_id === $this->viewingRevisionId, 404);

        $sort = $this->areaLineSorts[$area->id] ?? null;

        if (! in_array($sort['field'] ?? null, ['code', 'description'], true)) {
            return $area->lines;
        }

        return $area->lines->sortBy(fn (ProjectLine $line): string => (string) $line->getAttribute($sort['field']), SORT_NATURAL | SORT_FLAG_CASE, ($sort['direction'] ?? null) === 'desc');
    }

    private function pricingGroupKey(ProjectLine $line): string
    {
        if (blank($line->code)) {
            return 'line:'.$line->id;
        }

        return json_encode([$this->normaliseSku($line->code), $this->normaliseRef($line->ref)], JSON_THROW_ON_ERROR);
    }

    public function updatePricingRef(int $lineId, mixed $value): bool
    {
        abort_unless($this->canViewPrices(), 403);

        if (! $this->ensureViewingRevisionIsEditable()) {
            return false;
        }

        Validator::make(['ref' => $value], ['ref' => ['nullable', 'string', 'max:6']])->validate();

        $line = $this->findLineInViewingRevision($lineId);
        $ref = $this->normaliseRef($value);
        $groupKey = $this->pricingGroupKey($line);
        $code = filled($line->code) ? $this->normaliseSku($line->code) : null;
        $lines = $this->getAreas()->flatMap(fn (ProjectArea $area) => $area->lines);

        if ($ref !== null && $lines->contains(fn (ProjectLine $candidate): bool => $this->normaliseRef($candidate->ref) === $ref
            && (filled($candidate->code) ? $this->normaliseSku($candidate->code) : null) !== $code
        )) {
            Notification::make()->warning()->title('Ref already in use')->body('This Ref is already assigned to a different SKU in this revision.')->send();

            return false;
        }

        DB::transaction(function () use ($lines, $groupKey, $ref): void {
            foreach ($lines as $candidate) {
                if ($this->pricingGroupKey($candidate) === $groupKey) {
                    $this->updateLineField($candidate->id, 'ref', $ref);
                }
            }
        });

        return true;
    }

    public function updatePricingGroup(int $lineId, mixed $value): void
    {
        abort_unless($this->canViewPrices() && $this->canEditPrices(), 403);

        if (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        Validator::make(['price' => $value], [
            'price' => ['nullable', 'numeric', 'min:0', 'max:'.self::MaxProjectLinePrice],
        ])->validate();

        $line = $this->findLineInViewingRevision($lineId);
        $code = filled($line->code) ? $this->normaliseSku($line->code) : null;

        $lines = $this->getAreas()->flatMap(fn (ProjectArea $area) => $area->lines)
            ->filter(fn (ProjectLine $candidate): bool => $code === null
                ? $candidate->id === $line->id
                : filled($candidate->code) && $this->normaliseSku($candidate->code) === $code);

        DB::transaction(function () use ($lines, $value): void {
            foreach ($lines as $line) {
                $this->updateLineField($line->id, 'unit_price', $value);
            }
        });
    }

    public function updatePricingCover(int $lineId, string $field, mixed $value): bool
    {
        abort_unless(in_array($field, ['cover_1', 'cover_2', 'cover_3'], true), 404);

        if (! $this->ensureViewingRevisionCoverIsEditable()) {
            return false;
        }

        $validator = Validator::make(['cover' => $value], [
            'cover' => ['nullable', 'numeric', 'multiple_of:1', 'min:0', 'max:999'],
        ]);

        if ($validator->fails()) {
            Notification::make()->warning()->title('Enter a whole number from 0 to 999')->send();

            return false;
        }

        $line = $this->findLineInViewingRevision($lineId);
        abort_if($line->isNoOffer(), 403);
        $groupKey = $this->pricingGroupKey($line);
        $lines = $this->getAreas()->flatMap(fn (ProjectArea $area) => $area->lines)
            ->filter(fn (ProjectLine $candidate): bool => $this->pricingGroupKey($candidate) === $groupKey);

        DB::transaction(function () use ($lines, $field, $value): void {
            foreach ($lines as $candidate) {
                $this->updateLineField($candidate->id, $field, $value);
            }
        });

        return true;
    }

    /** @return array{qty: int, items: int, value: float, net_value: float} */
    public function getRevisionTotals(): array
    {
        $areas = $this->getAreas();

        return [
            'qty' => $areas->sum(fn (ProjectArea $area): int => $area->line_total_qty),
            'items' => $areas->sum(fn (ProjectArea $area): int => $area->lines->count()),
            'value' => $areas->sum(
                fn (ProjectArea $area): float => $area->lines->sum(
                    fn (ProjectLine $line): float => $line->totalLineTotalForProject($this->record)
                )
            ),
            'net_value' => $areas->sum(
                fn (ProjectArea $area): float => $area->lines->sum(
                    fn (ProjectLine $line): float => $line->netLineTotalForProject($this->record)
                )
            ),
        ];
    }

    private function afterProjectDetailsSaved(): void
    {
        $this->record->refresh();

        if (! $this->record->salesforce_project || ! $this->projectValueChangedDuringDetailsSave) {
            $this->logProjectDetailsSaved();

            return;
        }

        if (app(SalesforcePushControl::class)->disabled()) {
            Notification::make()
                ->title('Salesforce value update skipped')
                ->body('Salesforce pushes are currently paused, so the Opportunity Amount was not updated.')
                ->warning()
                ->send();

            $this->logProjectDetailsSaved();

            return;
        }

        $result = app(SalesforceService::class)->updateOpportunityAmount($this->record, (float) ($this->record->value ?? 0));

        if (! $result['success']) {
            Notification::make()
                ->title('Salesforce value update failed')
                ->body($result['message'] ?? 'The Opportunity Amount could not be updated.')
                ->danger()
                ->send();

            $this->logProjectDetailsSaved();

            return;
        }

        Notification::make()
            ->title('Salesforce value updated')
            ->body('Opportunity Amount updated to '.$this->record->formatCurrency((float) ($this->record->value ?? 0)).'.')
            ->success()
            ->send();

        $this->logProjectDetailsSaved();
    }

    private function amountsDiffer(mixed $before, mixed $after): bool
    {
        return $this->normaliseAmountForComparison($before) !== $this->normaliseAmountForComparison($after);
    }

    private function normaliseAmountForComparison(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }

    private function logProjectDetailsSaved(?string $salesforceUrl = null, ?string $filename = null): void
    {
        $payload = [];

        if ($salesforceUrl) {
            $payload['salesforce_pdf_url'] = $salesforceUrl;
        }

        if ($filename) {
            $payload['salesforce_pdf_filename'] = $filename;
        }

        ActivityLog::create([
            'user_id' => auth()->id(),
            'project_id' => $this->record->id,
            'action_type' => 'project.details_saved',
            'user_email_snapshot' => auth()->user()?->email ?? '',
            'project_name_snapshot' => $this->record->name,
            'revision_number' => $this->record->revision,
            'payload' => $payload === [] ? null : $payload,
        ]);
    }

    private function findAreaInViewingRevision(int $areaId): ProjectArea
    {
        return ProjectArea::where('id', $areaId)
            ->where('project_id', $this->record->id)
            ->where('project_revision_id', $this->viewingRevisionId)
            ->firstOrFail();
    }

    private function findLineInViewingRevision(int $lineId): ProjectLine
    {
        return ProjectLine::whereHas('area', function ($query): void {
            $query->where('project_id', $this->record->id)
                ->where('project_revision_id', $this->viewingRevisionId);
        })->findOrFail($lineId);
    }

    // ── Revision management ───────────────────────────────────────────────────

    #[Computed]
    public function projectRevisions(): Collection
    {
        return $this->record->revisions()->with('creator')->get();
    }

    #[Computed]
    public function isViewingRevisionValidated(): bool
    {
        return $this->viewingRevisionIsApproved();
    }

    public function setActiveRevision(int $revisionId): void
    {
        if (! $this->ensureProjectEditLockAvailable()) {
            return;
        }

        abort_unless($this->canCreateRevisions(), 403);

        $revision = ProjectRevision::where('project_id', $this->record->id)
            ->findOrFail($revisionId);

        $this->record->update([
            'active_revision_id' => $revision->id,
            'revision' => $revision->revision_number,
        ]);
        $this->record->syncStatusFromActiveRevision();

        $this->record->refresh();
        $this->viewingRevisionId = $revision->id;
        unset($this->isViewingRevisionValidated);
        $this->revisionsModalOpen = false;
    }

    public function toggleDesignComplete(): void
    {
        abort_unless($this->canMarkDesignComplete(), 403);

        if (! $this->ensureProjectEditLockAvailable()) {
            return;
        }

        if ($this->record->status === ProjectStatus::Archived) {
            Notification::make()
                ->title('Archived project')
                ->body('Restore the project before changing its status.')
                ->warning()
                ->send();

            return;
        }

        $nextStatus = $this->record->status === ProjectStatus::DesignComplete
            ? $this->record->statusFromActiveRevision()
            : ProjectStatus::DesignComplete;

        $this->record->update(['status' => $nextStatus]);
        $this->record->refresh();

        Notification::make()
            ->title($nextStatus === ProjectStatus::DesignComplete ? 'Design complete' : 'Design complete removed')
            ->body($nextStatus === ProjectStatus::DesignComplete
                ? 'This project is now marked as Design Complete.'
                : 'The project status has been recalculated from the active revision.')
            ->success()
            ->send();
    }

    public function createNewRevision(): void
    {
        if (! $this->ensureProjectEditLockAvailable()) {
            return;
        }

        abort_unless($this->canCreateRevisions(), 403);

        $sourceRevision = ProjectRevision::where('project_id', $this->record->id)
            ->findOrFail($this->viewingRevisionId);
        $wasDesignComplete = $this->record->status === ProjectStatus::DesignComplete;

        $newRevisionNumber = $this->record->revisions()->max('revision_number') + 1;

        $newRevision = ProjectRevision::create([
            'project_id' => $this->record->id,
            'revision_number' => $newRevisionNumber,
            'created_by' => auth()->id(),
        ]);

        ActivityLog::create([
            'user_id' => auth()->id(),
            'project_id' => $this->record->id,
            'action_type' => 'revision.created',
            'user_email_snapshot' => auth()->user()?->email ?? '',
            'project_name_snapshot' => $this->record->name,
            'revision_number' => $newRevisionNumber,
            'payload' => ['revision_number' => $newRevisionNumber],
        ]);

        foreach ($sourceRevision->areas()->with('lines')->get() as $area) {
            $newArea = ProjectArea::create([
                'project_id' => $this->record->id,
                'project_revision_id' => $newRevision->id,
                'name' => $area->name,
                'sort_order' => $area->sort_order,
            ]);

            foreach ($area->lines as $line) {
                $newArea->lines()->create($line->only([
                    'product_id', 'code', 'ref', 'description', 'qty', 'qty_is_each',
                    'type', 'unit_price', 'cover_1', 'cover_2', 'cover_3',
                    'notes', 'status', 'sort_order',
                    'approved', 'approved_at', 'approved_by',
                    'validation_flagged', 'validation_note',
                ]));
            }
        }

        $projectUpdates = [
            'active_revision_id' => $newRevision->id,
            'revision' => $newRevisionNumber,
        ];

        if ($wasDesignComplete) {
            $projectUpdates['status'] = ProjectStatus::InProgress;
        }

        $this->record->update($projectUpdates);

        if (! $wasDesignComplete) {
            $this->record->syncStatusFromActiveRevision();
        }

        $this->record->refresh();
        $this->viewingRevisionId = $newRevision->id;
        unset($this->isViewingRevisionValidated);
        $this->revisionsModalOpen = false;
    }

    // ── Area management ──────────────────────────────────────────────────────

    public function addArea(): void
    {
        if (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        $this->validate(['newAreaName' => 'required|string|min:1|max:255']);

        $maxSort = ProjectArea::where('project_revision_id', $this->viewingRevisionId)->max('sort_order') ?? -1;

        ProjectArea::create([
            'project_id' => $this->record->id,
            'project_revision_id' => $this->viewingRevisionId,
            'name' => trim($this->newAreaName),
            'sort_order' => $maxSort + 1,
        ]);

        $this->newAreaName = '';
    }

    public function removeArea(int $areaId): void
    {
        if (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        $this->findAreaInViewingRevision($areaId)->delete();
    }

    public function renameArea(int $areaId, mixed $name): void
    {
        if (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        $area = $this->findAreaInViewingRevision($areaId);
        $name = trim((string) $name);

        if ($name === '') {
            Notification::make()
                ->title('Area name required')
                ->warning()
                ->send();

            return;
        }

        if (mb_strlen($name) > 255) {
            Notification::make()
                ->title('Area name too long')
                ->body('Area names must be 255 characters or fewer.')
                ->warning()
                ->send();

            return;
        }

        if ($area->name !== $name) {
            $area->update(['name' => $name]);
        }
    }

    public function copyArea(int $areaId): void
    {
        if (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        $area = $this->findAreaInViewingRevision($areaId);

        DB::transaction(function () use ($area): void {
            $maxSort = ProjectArea::query()
                ->where('project_revision_id', $this->viewingRevisionId)
                ->lockForUpdate()
                ->max('sort_order') ?? -1;

            $areaCopy = ProjectArea::create([
                'project_id' => $this->record->id,
                'project_revision_id' => $this->viewingRevisionId,
                'name' => mb_substr($area->name, 0, 248).' - Copy',
                'sort_order' => $maxSort + 1,
            ]);

            foreach ($area->lines()->orderBy('sort_order')->get() as $line) {
                $lineCopy = $line->replicate();
                $lineCopy->project_area_id = $areaCopy->id;
                $lineCopy->approved = false;
                $lineCopy->approved_at = null;
                $lineCopy->approved_by = null;
                $lineCopy->validation_flagged = false;
                $lineCopy->validation_note = null;
                $lineCopy->save();
            }

            ProjectRevision::query()
                ->whereKey($this->viewingRevisionId)
                ->update([
                    'validated' => false,
                    'validated_at' => null,
                    'validated_by' => null,
                ]);
        });
    }

    // ── Tender management ────────────────────────────────────────────────────

    public function openTendersModal(): void
    {
        $this->tendersModalOpen = true;
    }

    public function closeTendersModal(): void
    {
        $this->tendersModalOpen = false;
        $this->closeTenderAccountPicker();
    }

    public function openTenderAccountPicker(): void
    {
        abort_unless($this->canManageProjectTenders(), 403);

        if (! $this->ensureProjectEditLockAvailable()) {
            return;
        }

        $this->tenderAccountPickerOpen = true;
        $this->tenderAccountSearch = '';
        $this->tenderAccountPage = 1;
        $this->tenderAccountSelections = [];
        $this->tenderAccountSearchError = null;
        unset($this->tenderAccountSearchResults);
    }

    public function closeTenderAccountPicker(): void
    {
        $this->tenderAccountPickerOpen = false;
        $this->tenderAccountSearch = '';
        $this->tenderAccountPage = 1;
        $this->tenderAccountSelections = [];
        $this->tenderAccountSearchError = null;
        unset($this->tenderAccountSearchResults);
    }

    public function updatedTenderAccountSearch(): void
    {
        $this->tenderAccountPage = 1;
        $this->tenderAccountSearchError = null;
        unset($this->tenderAccountSearchResults);
    }

    public function previousTenderAccountPage(): void
    {
        $this->tenderAccountPage = max(1, $this->tenderAccountPage - 1);
        unset($this->tenderAccountSearchResults);
    }

    public function nextTenderAccountPage(): void
    {
        if (! $this->tenderAccountSearchHasMoreResults()) {
            return;
        }

        $this->tenderAccountPage++;
        unset($this->tenderAccountSearchResults);
    }

    public function toggleTenderAccountSelection(string $accountId): void
    {
        if ($this->record->tenders()->where('salesforce_account_id', $accountId)->exists()) {
            return;
        }

        if (isset($this->tenderAccountSelections[$accountId])) {
            unset($this->tenderAccountSelections[$accountId]);

            return;
        }

        $account = collect($this->tenderAccountSearchResults)->firstWhere('id', $accountId);

        if (! is_array($account)) {
            return;
        }

        $this->tenderAccountSelections[$accountId] = [
            'name' => (string) $account['name'],
            'billing_street' => filled($account['billing_street'] ?? null) ? (string) $account['billing_street'] : null,
            'billing_city' => filled($account['billing_city'] ?? null) ? (string) $account['billing_city'] : null,
            'billing_state' => filled($account['billing_state'] ?? null) ? (string) $account['billing_state'] : null,
            'billing_postal_code' => filled($account['billing_postal_code'] ?? null) ? (string) $account['billing_postal_code'] : null,
            'phone' => filled($account['phone'] ?? null) ? (string) $account['phone'] : null,
            'cef_region' => filled($account['cef_region'] ?? null) ? (string) $account['cef_region'] : null,
        ];
    }

    public function addSelectedTenders(): void
    {
        abort_unless($this->canManageProjectTenders(), 403);

        if (! $this->ensureProjectEditLockAvailable()) {
            return;
        }

        if ($this->tenderAccountSelections === []) {
            return;
        }

        $projectHasPrimaryTender = $this->record->tenders()->where('is_primary', true)->exists();

        foreach ($this->tenderAccountSelections as $accountId => $account) {
            $isPrimary = ! $projectHasPrimaryTender;

            ProjectTender::query()->updateOrCreate(
                [
                    'project_id' => $this->record->id,
                    'salesforce_account_id' => $accountId,
                ],
                [
                    'account_name' => $account['name'],
                    'billing_city' => $account['billing_city'],
                    'cef_region' => $account['cef_region'],
                    'is_primary' => $isPrimary,
                    'account_payload' => [
                        'Id' => $accountId,
                        'Name' => $account['name'],
                        'BillingStreet' => $account['billing_street'],
                        'BillingCity' => $account['billing_city'],
                        'BillingState' => $account['billing_state'],
                        'BillingPostalCode' => $account['billing_postal_code'],
                        'Phone' => $account['phone'],
                        'CEF_Region__c' => $account['cef_region'],
                    ],
                    'created_by_id' => auth()->id(),
                ],
            );

            $projectHasPrimaryTender = true;
        }

        $count = count($this->tenderAccountSelections);
        $this->closeTenderAccountPicker();
        unset($this->projectTenders);

        Notification::make()
            ->title($count.' '.Str::plural('tender', $count).' added')
            ->success()
            ->send();
    }

    public function removeTender(int $tenderId): void
    {
        abort_unless($this->canManageProjectTenders(), 403);

        if (! $this->ensureProjectEditLockAvailable()) {
            return;
        }

        $tender = ProjectTender::query()
            ->where('project_id', $this->record->id)
            ->findOrFail($tenderId);

        $wasPrimary = $tender->is_primary;
        $tender->delete();

        if ($wasPrimary) {
            $this->ensureProjectHasPrimaryTender();
        }

        unset($this->projectTenders);
    }

    public function makeTenderPrimary(int $tenderId): void
    {
        abort_unless($this->canManageProjectTenders(), 403);

        if (! $this->ensureProjectEditLockAvailable()) {
            return;
        }

        $tender = ProjectTender::query()
            ->where('project_id', $this->record->id)
            ->findOrFail($tenderId);

        DB::transaction(function () use ($tender): void {
            ProjectTender::query()
                ->where('project_id', $this->record->id)
                ->update(['is_primary' => false]);

            $tender->update(['is_primary' => true]);
        });

        unset($this->projectTenders);
    }

    #[Computed]
    public function projectTenders(): Collection
    {
        return $this->record
            ->tenders()
            ->with('creator')
            ->get();
    }

    private function ensureProjectHasPrimaryTender(): void
    {
        $hasPrimary = $this->record->tenders()->where('is_primary', true)->exists();

        if ($hasPrimary) {
            return;
        }

        $firstTender = $this->record->tenders()->orderBy('id')->first();

        if ($firstTender) {
            $firstTender->update(['is_primary' => true]);
        }
    }

    #[Computed]
    public function tenderAccountSearchResults(): array
    {
        if (! $this->tenderAccountPickerOpen) {
            $this->tenderAccountSearchError = null;

            return [];
        }

        try {
            $result = app(SalesforceService::class)->searchAccountsResult(
                $this->tenderAccountSearch,
                self::TenderAccountPageSize + 1,
                ($this->tenderAccountPage - 1) * self::TenderAccountPageSize,
            );

            if (! $result['success']) {
                $this->tenderAccountSearchError = $result['message'] ?? 'Salesforce Account search failed.';

                return [];
            }

            $this->tenderAccountSearchError = null;

            return $result['records'];
        } catch (Throwable $throwable) {
            report($throwable);
            $this->tenderAccountSearchError = 'Salesforce Account search failed. The Account list could not be loaded.';

            return [];
        }
    }

    /**
     * @return array<int, array{id: string, name: string, billing_street: string|null, billing_city: string|null, billing_state: string|null, billing_postal_code: string|null, phone: string|null, cef_region: string|null}>
     */
    public function visibleTenderAccountSearchResults(): array
    {
        return array_slice($this->tenderAccountSearchResults, 0, self::TenderAccountPageSize);
    }

    public function tenderAccountSearchHasMoreResults(): bool
    {
        return count($this->tenderAccountSearchResults) > self::TenderAccountPageSize;
    }

    // ── Line management ───────────────────────────────────────────────────────

    public function openProductPicker(int $areaId): void
    {
        if (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        $this->productPickerAreaId = $areaId;
        $this->productSearch = '';
        $this->productSiteFilter = '';
        $this->productTypeFilter = '';
        $this->productPage = 1;
        $this->productSelections = [];
        $this->productPickerOpen = true;
    }

    public function closeProductPicker(): void
    {
        $this->productPickerOpen = false;
        $this->productPickerAreaId = null;
        $this->productSelections = [];
    }

    public function updatedProductSearch(): void
    {
        $this->productPage = 1;
    }

    public function updatedProductSiteFilter(): void
    {
        $this->productTypeFilter = '';
        $this->productPage = 1;
    }

    public function updatedProductTypeFilter(): void
    {
        $this->productPage = 1;
    }

    public function toggleProductSelection(int $productId): void
    {
        if (isset($this->productSelections[$productId])) {
            unset($this->productSelections[$productId]);
        } else {
            $this->productSelections[$productId] = ['qty' => 1];
        }
    }

    public function setProductSelectionQty(int $productId, int $qty): void
    {
        $this->productSelections[$productId] = ['qty' => max(1, $qty)];
    }

    public function addSelectedProducts(): void
    {
        if (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        if (! $this->productPickerAreaId || empty($this->productSelections)) {
            return;
        }

        $area = $this->findAreaInViewingRevision($this->productPickerAreaId);

        $maxSort = $area->lines()->max('sort_order') ?? -1;

        foreach ($this->productSelections as $productId => $selection) {
            $product = Product::find($productId);

            if (! $product) {
                continue;
            }

            $maxSort++;

            $area->lines()->create([
                'product_id' => $product->id,
                'code' => $product->sku,
                'description' => $product->displayDescription(),
                'qty' => $selection['qty'],
                'type' => ProjectLineType::Standard->value,
                'unit_price' => $product->price,
                ...$this->defaultLineCoverAttributes(),
                'status' => self::LineStatusPending,
                'sort_order' => $maxSort,
            ]);
        }

        $this->closeProductPicker();
    }

    public function openPasteProductsModal(int $areaId): void
    {
        if (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        $this->findAreaInViewingRevision($areaId);

        $this->pasteProductsAreaId = $areaId;
        $this->pastedProductData = '';
        $this->pasteProductsError = null;
        $this->pasteProductsMode = self::PasteModeMisos;
        $this->pasteAcrossAllAreas = true;
        $this->pasteProductsModalOpen = true;
    }

    public function updatedPasteProductsMode(): void
    {
        $this->pasteProductsError = null;
    }

    public function closePasteProductsModal(): void
    {
        $this->pasteProductsModalOpen = false;
        $this->pasteProductsAreaId = null;
        $this->pastedProductData = '';
        $this->pasteProductsError = null;
        $this->pasteProductsMode = self::PasteModeMisos;
        $this->pasteAcrossAllAreas = true;
    }

    public function addPastedProducts(): void
    {
        if (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        if (! $this->pasteProductsAreaId) {
            return;
        }

        $this->pasteProductsError = null;

        $area = $this->findAreaInViewingRevision($this->pasteProductsAreaId);

        if ($this->pasteProductsMode === self::PasteModeTechnical) {
            $this->addTechnicalPastedProducts();

            return;
        }

        $parsed = $this->parsePastedProductData();
        $rows = $parsed['rows'];
        $rejectedRows = $parsed['rejected'];

        if ($rows === []) {
            $this->pasteProductsError = $rejectedRows > 0
                ? $rejectedRows.' pasted '.Str::plural('row', $rejectedRows).' could not be imported. Check that each row has Qty and SKU columns.'
                : 'Paste product rows with Qty and SKU columns.';

            return;
        }

        $rowsBySku = collect($rows)
            ->keyBy(fn (array $row): string => $this->normaliseSku($row['sku']));

        $productsBySku = Product::query()
            ->whereIn(DB::raw('upper(sku)'), $rowsBySku->keys())
            ->get()
            ->keyBy(fn (Product $product): string => $this->normaliseSku($product->sku));

        $maxSort = $area->lines()->max('sort_order') ?? -1;

        try {
            DB::transaction(function () use ($area, $productsBySku, $rowsBySku, &$maxSort): void {
                $scopedLines = $this->pasteAcrossAllAreas
                    ? ProjectLine::query()
                        ->whereHas('area', fn ($query) => $query
                            ->where('project_id', $this->record->id)
                            ->where('project_revision_id', $this->viewingRevisionId))
                        ->get()
                    : $area->lines()->get();

                $linesBySku = $scopedLines
                    ->filter(fn (ProjectLine $line): bool => filled($line->code))
                    ->groupBy(fn (ProjectLine $line): string => $this->normaliseSku((string) $line->code));

                foreach ($linesBySku as $sku => $lines) {
                    if (! $rowsBySku->has($sku)) {
                        foreach ($lines as $line) {
                            $line->update($this->unpricedLineUpdateData());
                        }

                        continue;
                    }

                    /** @var array{qty: int, sku: string, unit_price: ?string} $row */
                    $row = $rowsBySku->get($sku);
                    /** @var Product|null $product */
                    $product = $productsBySku->get($sku);

                    foreach ($lines as $line) {
                        $line->update($this->pastedLineUpdateData($row, $product));
                    }
                }

                foreach ($rowsBySku as $sku => $row) {
                    if ($linesBySku->has($sku)) {
                        continue;
                    }

                    /** @var Product|null $product */
                    $product = $productsBySku->get($sku);
                    $maxSort++;

                    $area->lines()->create($this->lineCreateDataFromSku(
                        sku: $row['sku'],
                        qty: $row['qty'],
                        product: $product,
                        unitPrice: $row['unit_price'],
                        sortOrder: $maxSort,
                    ));
                }
            });
        } catch (Throwable $exception) {
            report($exception);

            $this->pasteProductsError = 'The pasted rows could not be saved. Please check the pasted data and try again.';

            return;
        }

        $this->closePasteProductsModal();

        if ($rejectedRows > 0) {
            Notification::make()
                ->title('Some products were not added')
                ->body($rejectedRows.' pasted '.Str::plural('row', $rejectedRows).' could not be imported. The valid rows were added.')
                ->warning()
                ->send();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function lineCreateDataFromSku(
        string $sku,
        int $qty,
        ?Product $product,
        ?string $unitPrice,
        int $sortOrder,
        ?string $ref = null,
        ?string $description = null,
    ): array {
        $specialOrderCode = ProjectLine::specialOrderCodeFor($sku);

        if ($specialOrderCode !== null) {
            return [
                'product_id' => null,
                'code' => $specialOrderCode->code,
                'ref' => $ref,
                'description' => $specialOrderCode->description,
                'qty' => $specialOrderCode->qty,
                'qty_is_each' => false,
                'type' => ProjectLineType::Custom->value,
                'unit_price' => $specialOrderCode->price,
                ...$this->defaultLineCoverAttributes(),
                'status' => self::LineStatusPriced,
                'approved' => ! $specialOrderCode->requires_approval,
                'approved_at' => $specialOrderCode->requires_approval ? null : now(),
                'approved_by' => null,
                'validation_flagged' => false,
                'validation_note' => null,
                'sort_order' => $sortOrder,
            ];
        }

        return [
            'product_id' => $product?->id,
            'code' => $product?->sku ?? $this->normaliseSku($sku),
            'ref' => $ref,
            'description' => $description ?? $product?->displayDescription() ?? '',
            'qty' => $qty,
            'type' => $product ? ProjectLineType::Standard->value : ProjectLineType::Custom->value,
            'unit_price' => $unitPrice ?? $product?->price,
            ...$this->defaultLineCoverAttributes(),
            'status' => self::LineStatusPriced,
            'sort_order' => $sortOrder,
        ];
    }

    private function addTechnicalPastedProducts(): void
    {
        $parsed = $this->parseTechnicalPastedProductData();

        if ($parsed['error'] !== null) {
            $this->pasteProductsError = $parsed['error'];

            return;
        }

        $rowsBySku = collect($parsed['areas'])
            ->flatMap(fn (array $area): array => $area['lines'])
            ->keyBy(fn (array $line): string => $this->normaliseSku($line['sku']));

        $productsBySku = Product::query()
            ->whereIn(DB::raw('upper(sku)'), $rowsBySku->keys())
            ->get()
            ->keyBy(fn (Product $product): string => $this->normaliseSku($product->sku));

        $existingPricing = $this->technicalPasteExistingPricing();
        $technicalPasteSummary = [
            'areas_replaced' => 0,
            'lines_added' => 0,
            'prices_preserved' => 0,
            'prices_defaulted' => 0,
            'prices_unmatched' => 0,
        ];

        try {
            DB::transaction(function () use ($parsed, $productsBySku, &$existingPricing, &$technicalPasteSummary): void {
                $technicalPasteSummary['areas_replaced'] = ProjectArea::query()
                    ->where('project_id', $this->record->id)
                    ->where('project_revision_id', $this->viewingRevisionId)
                    ->count();

                ProjectArea::query()
                    ->where('project_id', $this->record->id)
                    ->where('project_revision_id', $this->viewingRevisionId)
                    ->delete();

                foreach ($parsed['areas'] as $areaIndex => $areaData) {
                    $area = ProjectArea::create([
                        'project_id' => $this->record->id,
                        'project_revision_id' => $this->viewingRevisionId,
                        'name' => $areaData['name'],
                        'sort_order' => $areaIndex,
                    ]);

                    foreach ($areaData['lines'] as $lineIndex => $lineData) {
                        /** @var Product|null $product */
                        $product = $productsBySku->get($this->normaliseSku($lineData['sku']));
                        $description = $this->technicalLineDescription($lineData, $product);
                        $preservedPricing = $this->takeTechnicalPastePricing(
                            $existingPricing,
                            $areaData['name'],
                            $lineData['sku'],
                            $lineData['ref'],
                            $description,
                        );

                        if ($preservedPricing !== null) {
                            $technicalPasteSummary['prices_preserved']++;
                        } elseif ($product !== null || ProjectLine::specialOrderCodeFor($lineData['sku']) !== null) {
                            $technicalPasteSummary['prices_defaulted']++;
                        } else {
                            $technicalPasteSummary['prices_unmatched']++;
                        }

                        $createData = $this->lineCreateDataFromSku(
                            sku: $lineData['sku'],
                            qty: $lineData['qty'],
                            product: $product,
                            unitPrice: $preservedPricing['unit_price'] ?? null,
                            sortOrder: $lineIndex,
                            ref: $lineData['ref'],
                            description: $description,
                        );

                        if ($preservedPricing !== null && ProjectLine::specialOrderCodeFor($lineData['sku']) === null) {
                            $createData = [
                                ...$createData,
                                'cover_1' => $preservedPricing['cover_1'],
                                'cover_2' => $preservedPricing['cover_2'],
                                'cover_3' => $preservedPricing['cover_3'],
                            ];
                        }

                        $area->lines()->create($createData);
                        $technicalPasteSummary['lines_added']++;
                    }
                }
            });
        } catch (Throwable $exception) {
            report($exception);

            $this->pasteProductsError = 'The technical paste could not be saved. Please check the pasted data and try again.';

            return;
        }

        ActivityLog::create([
            'user_id' => auth()->id(),
            'project_id' => $this->record->id,
            'action_type' => 'technical_paste.applied',
            'user_email_snapshot' => auth()->user()?->email ?? '',
            'project_name_snapshot' => $this->record->name,
            'revision_number' => $this->record->revision,
            'payload' => $technicalPasteSummary,
        ]);

        Notification::make()
            ->title('Technical paste applied')
            ->body($technicalPasteSummary['prices_preserved'].' existing '.Str::plural('price', $technicalPasteSummary['prices_preserved']).' preserved. New or unmatched lines still need Sales review.')
            ->success()
            ->send();

        $this->closePasteProductsModal();
    }

    /**
     * @return array{exact: array<string, array<int, array<string, mixed>>>, fallback: array<string, array<int, array<string, mixed>>>}
     */
    private function technicalPasteExistingPricing(): array
    {
        $pricing = ['exact' => [], 'fallback' => []];

        $areas = ProjectArea::query()
            ->where('project_id', $this->record->id)
            ->where('project_revision_id', $this->viewingRevisionId)
            ->with('lines')
            ->get();

        foreach ($areas as $area) {
            foreach ($area->lines as $line) {
                if (blank($line->code) || $line->unit_price === null) {
                    continue;
                }

                $payload = [
                    'unit_price' => $line->unit_price,
                    'cover_1' => $line->cover_1,
                    'cover_2' => $line->cover_2,
                    'cover_3' => $line->cover_3,
                ];

                $exactKey = $this->technicalPastePriceKey($area->name, (string) $line->code, $line->ref, (string) $line->description);
                $fallbackKey = $this->technicalPastePriceKey(null, (string) $line->code, $line->ref, (string) $line->description);

                $pricing['exact'][$exactKey][] = $payload;
                $pricing['fallback'][$fallbackKey][] = $payload;
            }
        }

        return $pricing;
    }

    /**
     * @param  array{exact: array<string, array<int, array<string, mixed>>>, fallback: array<string, array<int, array<string, mixed>>>}  $pricing
     * @return array<string, mixed>|null
     */
    private function takeTechnicalPastePricing(array &$pricing, string $areaName, string $sku, ?string $ref, string $description): ?array
    {
        $exactKey = $this->technicalPastePriceKey($areaName, $sku, $ref, $description);
        $fallbackKey = $this->technicalPastePriceKey(null, $sku, $ref, $description);

        if (! empty($pricing['exact'][$exactKey])) {
            return array_shift($pricing['exact'][$exactKey]);
        }

        if (! empty($pricing['fallback'][$fallbackKey])) {
            return array_shift($pricing['fallback'][$fallbackKey]);
        }

        return null;
    }

    private function technicalPastePriceKey(?string $areaName, string $sku, ?string $ref, string $description): string
    {
        return implode('|', [
            $areaName === null ? '*' : $this->normaliseMatchText($areaName),
            $this->normaliseSku($sku),
            $this->normaliseRef($ref) ?? '',
            $this->normaliseMatchText($description),
        ]);
    }

    private function normaliseMatchText(string $value): string
    {
        return (string) str($value)->squish()->lower();
    }

    public function notifyApprovedRevisionLocked(): void
    {
        Notification::make()
            ->title('Revision locked')
            ->body(self::ApprovedRevisionLockedMessage)
            ->warning()
            ->send();
    }

    public function notifyProjectEditLocked(): void
    {
        Notification::make()
            ->title('Project locked')
            ->body($this->projectLockAutoReleased
                ? 'Your edit lock expired due to inactivity. Return to the project list and reopen the project to continue.'
                : 'Another user is editing this project. You can view it, but changes are disabled until the lock is released.')
            ->warning()
            ->send();
    }

    /**
     * @return array<string, mixed>
     */
    private function unpricedLineUpdateData(): array
    {
        return [
            'status' => self::LineStatusUnpriced,
            'approved' => false,
            'approved_at' => null,
            'approved_by' => null,
            'validation_flagged' => false,
            'validation_note' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function specialOrderLineUpdateData(string $code): array
    {
        $specialOrderCode = ProjectLine::specialOrderCodeFor($code);

        abort_unless($specialOrderCode !== null, 404);

        return [
            'product_id' => null,
            'code' => $specialOrderCode->code,
            'description' => $specialOrderCode->description,
            'qty' => $specialOrderCode->qty,
            'qty_is_each' => false,
            'type' => ProjectLineType::Custom->value,
            'unit_price' => $specialOrderCode->price,
            'status' => self::LineStatusPriced,
            'approved' => ! $specialOrderCode->requires_approval,
            'approved_at' => $specialOrderCode->requires_approval ? null : now(),
            'approved_by' => null,
            'validation_flagged' => false,
            'validation_note' => null,
        ];
    }

    /**
     * @param  array{qty: int, sku: string, unit_price: ?string}  $row
     * @return array<string, mixed>
     */
    private function pastedLineUpdateData(array $row, ?Product $product): array
    {
        if (ProjectLine::specialOrderCodeFor($row['sku']) !== null) {
            return $this->specialOrderLineUpdateData($row['sku']);
        }

        $data = [
            'product_id' => $product?->id,
            'code' => $product?->sku ?? $this->normaliseSku($row['sku']),
            'description' => $product?->displayDescription() ?? '',
            'type' => $product ? ProjectLineType::Standard->value : ProjectLineType::Custom->value,
            'unit_price' => $row['unit_price'] ?? $product?->price,
            'status' => self::LineStatusPriced,
            'approved' => false,
            'approved_at' => null,
            'approved_by' => null,
            'validation_flagged' => false,
            'validation_note' => null,
        ];

        if (! $this->pasteAcrossAllAreas) {
            $data['qty'] = $row['qty'];
            $data['qty_is_each'] = false;
        }

        return $data;
    }

    private function normaliseSku(string $sku): string
    {
        $specialOrderCode = ProjectLine::specialOrderCodeFor($sku);

        if ($specialOrderCode !== null) {
            return $specialOrderCode->code;
        }

        return substr(strtoupper(trim($sku)), 0, 255);
    }

    private function normaliseRef(?string $ref): ?string
    {
        $ref = trim((string) $ref);

        if ($ref === '') {
            return null;
        }

        return strtoupper(substr($ref, 0, 6));
    }

    /**
     * @param  array{description: string}  $lineData
     */
    private function technicalLineDescription(array $lineData, ?Product $product): string
    {
        $description = trim($lineData['description']);

        if ($description !== '') {
            return substr($description, 0, 255);
        }

        return substr($product?->displayDescription() ?? '', 0, 255);
    }

    /**
     * @return array{rows: array<int, array{qty: int, sku: string, unit_price: ?string}>, rejected: int}
     */
    private function parsePastedProductData(): array
    {
        $rows = [];
        $rejected = 0;
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return ['rows' => $rows, 'rejected' => 0];
        }

        fwrite($handle, $this->normaliseVisibleTabDelimiters($this->pastedProductData));
        rewind($handle);

        while (($columns = fgetcsv($handle, 0, "\t", '"', '')) !== false) {
            $qty = trim((string) ($columns[0] ?? ''));
            $sku = trim((string) ($columns[1] ?? ''));
            $price = $this->pastedProductPrice($columns);

            if ($qty === '' && $sku === '' && $price === '') {
                continue;
            }

            if ($this->isPastedProductHeader($qty, $sku)) {
                continue;
            }

            if (! is_numeric($qty) || $sku === '' || ($price !== '' && ! is_numeric($price))) {
                $rejected++;

                continue;
            }

            $rows[] = [
                'qty' => min(self::MaxUnsignedInteger, max(1, (int) $qty)),
                'sku' => substr($sku, 0, 255),
                'unit_price' => $price === '' ? null : number_format(min(self::MaxProjectLinePrice, max(0, (float) $price)), 2, '.', ''),
            ];
        }

        fclose($handle);

        return ['rows' => $rows, 'rejected' => $rejected];
    }

    /**
     * @param  array<int, string|null>  $columns
     */
    private function pastedProductPrice(array $columns): string
    {
        if (! $this->canEditPrices()) {
            return '';
        }

        if (count($columns) >= 6) {
            return trim((string) ($columns[5] ?? ''));
        }

        if (count($columns) >= 4) {
            return trim((string) ($columns[3] ?? ''));
        }

        return '';
    }

    private function isPastedProductHeader(string $qty, string $sku): bool
    {
        return strtolower($qty) === 'qty' && strtolower($sku) === 'sku';
    }

    /**
     * @return array{areas: array<int, array{name: string, lines: array<int, array{sku: string, ref: ?string, qty: int, description: string}>}>, error: ?string}
     */
    private function parseTechnicalPastedProductData(): array
    {
        $input = trim(str_replace(["\r\n", "\r"], "\n", $this->normaliseVisibleTabDelimiters($this->pastedProductData)));

        if ($input === '') {
            return ['areas' => [], 'error' => 'Paste technical data with an area name, product rows, and blank rows between areas.'];
        }

        $areas = [];
        $blocks = preg_split("/\n[ \t]*\n/", $input) ?: [];

        foreach ($blocks as $blockIndex => $block) {
            $lines = collect(explode("\n", trim($block)))
                ->map(fn (string $line): string => trim($line))
                ->filter(fn (string $line): bool => $line !== '')
                ->values();

            if ($lines->count() < 2) {
                return ['areas' => [], 'error' => 'Each technical paste area must include an area name followed by at least one product row.'];
            }

            $areaName = $lines->first();
            $areaColumns = $this->parseDelimitedPasteLine($areaName);
            $filledAreaColumns = array_filter($areaColumns, fn (string $column): bool => $column !== '');

            if ($areaName === '' || count($filledAreaColumns) > 1) {
                return ['areas' => [], 'error' => 'Area names must be on their own line.'];
            }

            $areaRows = [];

            foreach ($lines->slice(1)->values() as $lineIndex => $line) {
                $row = $this->parseTechnicalProductRow($line);

                if ($row['error'] !== null) {
                    return [
                        'areas' => [],
                        'error' => 'Technical paste row '.($lineIndex + 2).' in "'.$areaName.'" is invalid: '.$row['error'],
                    ];
                }

                $areaRows[] = $row['line'];
            }

            $areas[] = [
                'name' => $areaName,
                'lines' => $areaRows,
            ];
        }

        if ($areas === []) {
            return ['areas' => [], 'error' => 'No technical paste areas were found.'];
        }

        return ['areas' => $areas, 'error' => null];
    }

    /**
     * @return array{line: array{sku: string, ref: ?string, qty: int, description: string}, error: ?string}
     */
    private function parseTechnicalProductRow(string $line): array
    {
        $columns = $this->parseDelimitedPasteLine($line);

        if (count($columns) < 2) {
            return ['line' => ['sku' => '', 'ref' => null, 'qty' => 0, 'description' => ''], 'error' => 'expected SKU and QTY columns.'];
        }

        $sku = trim((string) ($columns[0] ?? ''));
        $ref = null;
        $qty = '';
        $description = '';

        if ($sku === '') {
            return ['line' => ['sku' => '', 'ref' => null, 'qty' => 0, 'description' => ''], 'error' => 'SKU is required.'];
        }

        if (count($columns) === 2 || $this->isPositiveInteger($columns[1] ?? '')) {
            $qty = trim((string) ($columns[1] ?? ''));
            $description = trim(implode(' ', array_slice($columns, 2)));
        } else {
            $ref = $this->normaliseRef($columns[1] ?? null);
            $qty = trim((string) ($columns[2] ?? ''));
            $description = trim(implode(' ', array_slice($columns, 3)));
        }

        if (! $this->isPositiveInteger($qty)) {
            return ['line' => ['sku' => '', 'ref' => null, 'qty' => 0, 'description' => ''], 'error' => 'QTY must be a whole number greater than zero.'];
        }

        return [
            'line' => [
                'sku' => substr($sku, 0, 255),
                'ref' => $ref,
                'qty' => min(self::MaxUnsignedInteger, (int) $qty),
                'description' => substr($description, 0, 255),
            ],
            'error' => null,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function parseDelimitedPasteLine(string $line): array
    {
        $delimiter = str_contains($line, "\t") ? "\t" : ',';

        return array_map(
            fn (?string $column): string => trim((string) $column),
            str_getcsv($line, $delimiter, '"', ''),
        );
    }

    private function normaliseVisibleTabDelimiters(string $value): string
    {
        return str_replace(self::VisibleTabDelimiter, "\t", $value);
    }

    private function isPositiveInteger(mixed $value): bool
    {
        $value = trim((string) $value);

        return ctype_digit($value) && (int) $value > 0;
    }

    #[Computed]
    public function productPickerProducts(): LengthAwarePaginator
    {
        return Product::query()
            ->when(
                $this->productSearch,
                fn ($q) => $q->where(function ($q): void {
                    $q->where('product_name', 'like', "%{$this->productSearch}%")
                        ->orWhere('sku', 'like', "%{$this->productSearch}%")
                        ->orWhere('description', 'like', "%{$this->productSearch}%");
                })
            )
            ->when($this->productSiteFilter, fn ($q) => $q->where('site', $this->productSiteFilter))
            ->when($this->productTypeFilter, fn ($q) => $q->where('type_name', $this->productTypeFilter))
            ->orderBy('product_name')
            ->paginate(15, ['*'], 'product_page', $this->productPage);
    }

    #[Computed]
    public function productSiteOptions(): array
    {
        return Product::query()
            ->whereNotNull('site')
            ->distinct()
            ->orderBy('site')
            ->pluck('site')
            ->toArray();
    }

    #[Computed]
    public function productTypeOptions(): array
    {
        return Product::query()
            ->whereNotNull('type_name')
            ->when($this->productSiteFilter, fn ($q) => $q->where('site', $this->productSiteFilter))
            ->distinct()
            ->orderBy('type_name')
            ->pluck('type_name')
            ->toArray();
    }

    public function addProduct(int $areaId): void
    {
        if (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        $this->openProductPicker($areaId);
    }

    public function addBlankLine(int $areaId): void
    {
        if (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        $area = $this->findAreaInViewingRevision($areaId);

        $maxSort = $area->lines()->max('sort_order') ?? -1;

        $area->lines()->create([
            'description' => '',
            'qty' => 1,
            'type' => ProjectLineType::Custom->value,
            ...$this->defaultLineCoverAttributes(),
            'sort_order' => $maxSort + 1,
        ]);
    }

    public function updateLineField(int $lineId, string $field, mixed $value): void
    {
        $allowed = ['code', 'ref', 'description', 'qty', 'unit_price', 'notes', 'cover_1', 'cover_2', 'cover_3'];
        $coverFields = ['cover_1', 'cover_2', 'cover_3'];

        if (! in_array($field, $allowed, true)) {
            return;
        }

        if (in_array($field, $coverFields, true)) {
            if (! $this->ensureViewingRevisionCoverIsEditable()) {
                return;
            }
        } elseif (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        if ($field === 'unit_price' && ! $this->canEditPrices()) {
            abort(403);
        }

        if (in_array($field, $coverFields, true) && ! $this->canEditCover()) {
            abort(403);
        }

        $line = $this->findLineInViewingRevision($lineId);

        if ($field === 'code') {
            $code = $this->normaliseSku((string) $value);

            if ($code === $this->normaliseSku((string) $line->code)) {
                return;
            }

            $data = $this->lineCodeUpdateData((string) $value, $line);

            if (! $this->lineDataWouldChange($line, $data)) {
                return;
            }

            $line->update($data);

            return;
        }

        if ($field === 'qty') {
            Validator::make(['qty' => $value], [
                'qty' => ['nullable', function (string $attribute, mixed $quantity, \Closure $fail): void {
                    if (! ProjectLine::isEachQuantity($quantity)
                        && (! (is_string($quantity) || is_int($quantity)) || ! preg_match('/\A[0-9]+\z/', trim((string) $quantity)))) {
                        $fail('Quantity must be a whole number or Each.');
                    }
                }],
            ])->validate();
        }

        if ($field === 'qty' && $line->isNoOffer()) {
            if ((int) $line->qty === 0 && $line->approved && ! $line->validation_flagged && blank($line->validation_note)) {
                return;
            }

            $line->update([
                'qty' => 0,
                'qty_is_each' => false,
                'approved' => true,
                'approved_at' => now(),
                'approved_by' => null,
                'validation_flagged' => false,
                'validation_note' => null,
            ]);

            return;
        }

        if ($line->isNoOffer() && $field !== 'ref') {
            $data = $this->specialOrderLineUpdateData((string) $line->code);

            if (! $this->lineDataWouldChange($line, $data)) {
                return;
            }

            $line->update($data);

            return;
        }

        if ($field === 'ref') {
            $value = ($value !== '' && $value !== null)
                ? strtoupper(substr((string) $value, 0, 6))
                : null;

            if ($this->lineFieldValueMatches($line, 'ref', $value)) {
                return;
            }

            $line->update([
                'ref' => $value,
                'approved' => false,
                'approved_at' => null,
                'approved_by' => null,
                'validation_flagged' => false,
                'validation_note' => null,
            ]);

            return;
        }

        $quantityIsEach = $field === 'qty' && ProjectLine::isEachQuantity($value);
        $value = $quantityIsEach ? null : $this->normaliseLineFieldValue($field, $value);

        if ($this->lineFieldValueMatches($line, $field, $value)
            && ($field !== 'qty' || $line->qty_is_each === $quantityIsEach)) {
            return;
        }

        $line->update([
            ...($field === 'qty' ? ['qty_is_each' => $quantityIsEach] : []),
            $field => $value,
            'approved' => false,
            'approved_at' => null,
            'approved_by' => null,
            'validation_flagged' => false,
            'validation_note' => null,
        ]);

        if ($field === 'description' && $line->product_id !== null) {
            $line->refresh();
            $this->recalculateLineType($line);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function lineDataWouldChange(ProjectLine $line, array $data): bool
    {
        return collect($data)
            ->except(['approved', 'approved_at', 'approved_by', 'validation_flagged', 'validation_note'])
            ->contains(fn (mixed $value, string $field): bool => ! $this->lineFieldValueMatches($line, $field, $value));
    }

    private function lineFieldValueMatches(ProjectLine $line, string $field, mixed $value): bool
    {
        $current = $line->getAttribute($field);

        if ($current instanceof \BackedEnum) {
            $current = $current->value;
        }

        if ($field === 'description') {
            $current = $line->getRawOriginal('description');
        }

        if (in_array($field, ['unit_price', 'cover_1', 'cover_2', 'cover_3'], true)) {
            return $this->normaliseComparableNumber($current) === $this->normaliseComparableNumber($value);
        }

        if ($field === 'qty') {
            return (int) $current === (int) $value;
        }

        return (string) ($current ?? '') === (string) ($value ?? '');
    }

    private function normaliseComparableNumber(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }

    /**
     * @return array<string, mixed>
     */
    private function lineCodeUpdateData(string $value, ?ProjectLine $line = null): array
    {
        $code = $this->normaliseSku($value);

        if (ProjectLine::specialOrderCodeFor($code) !== null) {
            return $this->specialOrderLineUpdateData($code);
        }

        $data = [
            'product_id' => null,
            'code' => $code !== '' ? $code : null,
            'description' => '',
            'type' => ProjectLineType::Custom->value,
            'unit_price' => $code !== '' ? 0 : null,
            'status' => $code !== '' ? self::LineStatusPriced : null,
            'approved' => false,
            'approved_at' => null,
            'approved_by' => null,
            'validation_flagged' => false,
            'validation_note' => null,
        ];

        if ($code === '') {
            return $this->preserveExistingPriceForNonPricingUser($data, $line);
        }

        $product = Product::query()
            ->where('sku', $code)
            ->first();

        if (! $product) {
            return $this->preserveExistingPriceForNonPricingUser($data, $line);
        }

        return $this->preserveExistingPriceForNonPricingUser([
            ...$data,
            'product_id' => $product->id,
            'code' => $product->sku,
            'description' => $product->displayDescription(),
            'type' => ProjectLineType::Standard->value,
            'unit_price' => $product->price,
            'status' => self::LineStatusPriced,
        ], $line);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function preserveExistingPriceForNonPricingUser(array $data, ?ProjectLine $line): array
    {
        if ($this->canEditPrices() || $line === null || $line->unit_price === null) {
            return $data;
        }

        $data['unit_price'] = $line->unit_price;

        return $data;
    }

    private function normaliseLineFieldValue(string $field, mixed $value): mixed
    {
        if ($value === '' || $value === null) {
            return null;
        }

        if ($field === 'qty') {
            return min(self::MaxUnsignedInteger, max(1, (int) $value));
        }

        if ($field === 'code') {
            return $this->normaliseSku((string) $value);
        }

        if ($field === 'unit_price') {
            return number_format(min(self::MaxProjectLinePrice, max(0, (float) $value)), 2, '.', '');
        }

        if (in_array($field, ['cover_1', 'cover_2', 'cover_3'], true)) {
            return number_format(min(999.99, max(0, (float) $value)), 2, '.', '');
        }

        if ($field === 'description') {
            return substr((string) $value, 0, 255);
        }

        return $value;
    }

    private function recalculateLineType(ProjectLine $line): void
    {
        $product = Product::find($line->product_id);

        if ($product === null) {
            return;
        }

        $unchanged = $line->code === $product->sku
            && $line->description === $product->displayDescription();

        $newType = $unchanged ? ProjectLineType::Standard : ProjectLineType::Modified;

        if ($line->type !== $newType) {
            $line->update(['type' => $newType->value]);
        }
    }

    public function duplicateLine(int $lineId): void
    {
        if (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        $line = $this->findLineInViewingRevision($lineId);

        $siblings = ProjectLine::where('project_area_id', $line->project_area_id)
            ->orderBy('sort_order')
            ->pluck('id')
            ->toArray();

        $copy = $line->replicate();
        $copy->approved = false;
        $copy->approved_at = null;
        $copy->approved_by = null;
        $copy->validation_flagged = false;
        $copy->validation_note = null;
        $copy->save();

        $pos = array_search($lineId, $siblings);
        array_splice($siblings, $pos + 1, 0, [$copy->id]);

        foreach ($siblings as $i => $id) {
            ProjectLine::where('id', $id)->update(['sort_order' => $i]);
        }
    }

    public function deleteLine(int $lineId): void
    {
        if (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        $this->findLineInViewingRevision($lineId)->delete();
    }

    public function sortLine(int $lineId, int $newPosition, int $targetAreaId): void
    {
        if (! $this->ensureViewingRevisionIsEditable()) {
            return;
        }

        $line = $this->findLineInViewingRevision($lineId);
        $targetArea = $this->findAreaInViewingRevision($targetAreaId);

        $sourceAreaId = $line->project_area_id;

        DB::transaction(function () use ($line, $lineId, $newPosition, $targetArea, $sourceAreaId): void {
            if ($sourceAreaId !== $targetArea->id) {
                $line->update(['project_area_id' => $targetArea->id]);
            }

            $targetSiblings = ProjectLine::where('project_area_id', $targetArea->id)
                ->where('id', '!=', $lineId)
                ->orderBy('sort_order')
                ->pluck('id')
                ->toArray();

            array_splice($targetSiblings, $newPosition, 0, [$lineId]);

            foreach ($targetSiblings as $i => $id) {
                ProjectLine::where('id', $id)->update(['sort_order' => $i]);
            }

            if ($sourceAreaId !== $targetArea->id) {
                ProjectLine::where('project_area_id', $sourceAreaId)
                    ->orderBy('sort_order')
                    ->get()
                    ->each(fn ($l, $i) => $l->update(['sort_order' => $i]));
            }
        });
    }

    private function ensureViewingRevisionIsEditable(): bool
    {
        abort_unless($this->canEditLines(), 403);

        if (! $this->ensureProjectEditLockAvailable()) {
            return false;
        }

        if ($this->viewingRevisionIsApproved()) {
            unset($this->isViewingRevisionValidated);
            $this->notifyApprovedRevisionLocked();

            return false;
        }

        return true;
    }

    private function ensureViewingRevisionCoverIsEditable(): bool
    {
        abort_unless($this->canEditCover(), 403);

        if (! $this->ensureProjectEditLockAvailable()) {
            return false;
        }

        if (! $this->projectHasCover()) {
            return false;
        }

        if ($this->viewingRevisionIsApproved()) {
            unset($this->isViewingRevisionValidated);
            $this->notifyApprovedRevisionLocked();

            return false;
        }

        return true;
    }

    private function ensureProjectEditLockAvailable(): bool
    {
        if (! $this->projectEditLocked()) {
            return true;
        }

        $this->notifyProjectEditLocked();

        return false;
    }

    private function viewingRevisionIsApproved(): bool
    {
        if (! $this->viewingRevisionId) {
            return false;
        }

        return ProjectRevision::where('project_id', $this->record->id)
            ->whereKey($this->viewingRevisionId)
            ->where('status', ProjectRevisionStatus::Approved->value)
            ->exists();
    }

    public function canViewPrices(): bool
    {
        return auth()->user()?->can('pricing.view') ?? false;
    }

    public function canEditPrices(): bool
    {
        return auth()->user()?->can('pricing.update') ?? false;
    }

    public function canEditCover(): bool
    {
        return $this->canViewPrices() && (auth()->user()?->can('cover.update') ?? false);
    }

    public function projectHasCover(): bool
    {
        return (bool) $this->record->has_cover;
    }

    public function canEditLines(): bool
    {
        return auth()->user()?->can('projects.update-lines') ?? false;
    }

    public function canEditProjectDetails(): bool
    {
        return auth()->user()?->can('projects.update-details') ?? false;
    }

    public function canMarkDesignComplete(): bool
    {
        return auth()->user()?->can('projects.mark-design-complete') ?? false;
    }

    public function canManageProjectTenders(): bool
    {
        return auth()->user()?->can('projects.manage-tenders') ?? false;
    }

    public function canCreateRevisions(): bool
    {
        return auth()->user()?->can('revisions.create') ?? false;
    }

    public function canProduceUnpricedSchedule(): bool
    {
        return auth()->user()?->can('output.produce-unpriced-schedule') ?? false;
    }

    /**
     * @return array{cover_1: mixed, cover_2: mixed, cover_3: mixed}
     */
    private function defaultLineCoverAttributes(): array
    {
        if (! $this->projectHasCover()) {
            return [
                'cover_1' => null,
                'cover_2' => null,
                'cover_3' => null,
            ];
        }

        return [
            'cover_1' => $this->record->cover_1,
            'cover_2' => $this->record->cover_2,
            'cover_3' => $this->record->cover_3,
        ];
    }
}
