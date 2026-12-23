<?php

namespace App\Models;

use App\Enums\ProjectRevisionStatus;
use App\Enums\ProjectStatus;
use App\Enums\ProjectVisibility;
use App\Services\SalesforceEnvironment;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'user_id',
    'name',
    'reference_number',
    'customer_name',
    'contractor',
    'site_location',
    'owner_email',
    'owner_name',
    'created_by_email',
    'department',
    'date',
    'revision',
    'active_revision_id',
    'visibility',
    'team_id',
    'status',
    'branch_name',
    'has_cover',
    'cover_direction',
    'cover_percentage',
    'cover_1',
    'cover_2',
    'cover_3',
    'value',
    'currency',
    'quote_notes',
    'internal_notes',
    'general_notes',
    'last_edited_at',
    'last_edited_by',
    'business_unit',
    'salesforce_project',
    'salesforce_id',
    'salesforce_status',
])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    public function getRouteKey()
    {
        return $this->reference_number ?: $this->getKey();
    }

    public function getRouteKeyName(): string
    {
        return 'reference_number';
    }

    public function resolveRouteBinding($value, $field = null)
    {
        if ($field !== null && $field !== $this->getRouteKeyName()) {
            return parent::resolveRouteBinding($value, $field);
        }

        return static::query()
            ->where('reference_number', $value)
            ->when(ctype_digit((string) $value), function ($query) use ($value): void {
                $query->orWhere($this->getKeyName(), (int) $value);
            })
            ->first();
    }

    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        if ($field !== null && $field !== $this->getRouteKeyName()) {
            return parent::resolveRouteBindingQuery($query, $value, $field);
        }

        return $query->where(function ($query) use ($value): void {
            $query->where('reference_number', $value)
                ->when(ctype_digit((string) $value), function ($query) use ($value): void {
                    $query->orWhere($this->getKeyName(), (int) $value);
                });
        });
    }

    protected function casts(): array
    {
        return [
            'last_edited_at' => 'datetime',
            'visibility' => ProjectVisibility::class,
            'status' => ProjectStatus::class,
            'date' => 'date',
            'value' => 'decimal:2',
            'currency' => 'string',
            'has_cover' => 'boolean',
            'cover_1' => 'decimal:2',
            'cover_2' => 'decimal:2',
            'cover_3' => 'decimal:2',
            'salesforce_project' => 'boolean',
            'salesforce_status' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getCurrencySymbol(): string
    {
        return self::symbolForCurrency($this->currency);
    }

    public static function symbolForCurrency(?string $currency): string
    {
        return match (strtoupper((string) ($currency ?: 'GBP'))) {
            'EUR' => '€',
            'GBP' => '£',
            default => strtoupper((string) $currency).' ',
        };
    }

    public function formatCurrency(float|int|string|null $value): string
    {
        return $this->getCurrencySymbol().number_format((float) $value, 2);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function lastEditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_edited_by');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(ProjectRevision::class)->orderBy('revision_number');
    }

    public function activeRevision(): BelongsTo
    {
        return $this->belongsTo(ProjectRevision::class, 'active_revision_id');
    }

    public function documentPacks(): HasMany
    {
        return $this->hasMany(DocumentPack::class)->orderBy('name');
    }

    public function tenders(): HasMany
    {
        return $this->hasMany(ProjectTender::class)
            ->orderByDesc('is_primary')
            ->orderBy('account_name');
    }

    public function lock(): HasOne
    {
        return $this->hasOne(ProjectLock::class);
    }

    /** @deprecated Use areas through a specific revision instead */
    public function areas(): HasMany
    {
        return $this->hasMany(ProjectArea::class)->orderBy('sort_order');
    }

    /**
     * Users currently viewing this project (presence within the last 90 seconds),
     * excluding the authenticated user.
     *
     * @return HasManyThrough<User, ProjectPresence>
     */
    public function activeViewers(): HasManyThrough
    {
        return $this->hasManyThrough(
            User::class,
            ProjectPresence::class,
            'project_id',
            'id',
            'id',
            'user_id',
        )->where('project_presences.last_seen_at', '>=', now()->subSeconds(90))
            ->where('project_presences.user_id', '!=', auth()->id() ?? 0);
    }

    public function syncStatusFromActiveRevision(): void
    {
        if (in_array($this->status, [ProjectStatus::Archived, ProjectStatus::DesignComplete], true)) {
            return;
        }

        $this->updateQuietly(['status' => $this->statusFromActiveRevision()]);
    }

    public function statusFromActiveRevision(): ProjectStatus
    {
        $this->loadMissing('activeRevision');

        return match (true) {
            $this->activeRevisionHasGeneratedQuote() => ProjectStatus::Quoted,
            $this->activeRevision?->status === ProjectRevisionStatus::Approved => ProjectStatus::Approved,
            $this->activeRevisionHasScheduleProducts() => ProjectStatus::InProgress,
            default => ProjectStatus::Draft,
        };
    }

    /** @return array<string, mixed>|null */
    public function currentSalesforceStatus(): ?array
    {
        if (! $this->salesforce_project || blank($this->salesforce_id)) {
            return null;
        }

        $status = $this->salesforce_status[app(SalesforceEnvironment::class)->current()] ?? null;

        return is_array($status) && ($status['id'] ?? null) === $this->salesforce_id ? $status : null;
    }

    public function isVisibleTo(User $user): bool
    {
        if (! in_array($this->business_unit, $user->business_units ?? [], true)) {
            return false;
        }

        if ($user->isAdministrator()) {
            return true;
        }

        if ($this->visibility === ProjectVisibility::Open || $this->user_id === $user->id) {
            return true;
        }

        if ($this->visibility !== ProjectVisibility::Team || $this->team_id === null) {
            return false;
        }

        return $user->teams()->whereKey($this->team_id)->exists();
    }

    public function markApprovalRequested(): void
    {
        if ($this->status === ProjectStatus::Archived) {
            return;
        }

        $this->update(['status' => ProjectStatus::ApprovalRequested]);
    }

    public function markQuoted(ProjectRevision $revision): void
    {
        if ($revision->project_id !== $this->id) {
            return;
        }

        if ($revision->quoted_at === null) {
            $revision->updateQuietly(['quoted_at' => now()]);
        }

        if ($this->status === ProjectStatus::Archived || $this->active_revision_id !== $revision->id) {
            return;
        }

        $this->updateQuietly(['status' => ProjectStatus::Quoted]);
    }

    private function activeRevisionHasScheduleProducts(): bool
    {
        if (! $this->active_revision_id) {
            return false;
        }

        return ProjectLine::whereHas('area', function ($query): void {
            $query->where('project_id', $this->id)
                ->where('project_revision_id', $this->active_revision_id);
        })
            ->whereNotNull('code')
            ->where('code', '!=', '')
            ->exists();
    }

    private function activeRevisionHasGeneratedQuote(): bool
    {
        if (! $this->activeRevision) {
            return false;
        }

        return $this->activeRevision->quoted_at !== null;
    }

    protected static function booted(): void
    {
        static::created(function (Project $project): void {
            $revision = ProjectRevision::create([
                'project_id' => $project->id,
                'revision_number' => 1,
                'created_by' => $project->user_id,
            ]);

            ProjectArea::create([
                'project_id' => $project->id,
                'project_revision_id' => $revision->id,
                'name' => 'Ground Floor',
                'sort_order' => 0,
            ]);

            $project->updateQuietly(['active_revision_id' => $revision->id]);
        });
    }
}
