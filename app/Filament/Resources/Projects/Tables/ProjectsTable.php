<?php

namespace App\Filament\Resources\Projects\Tables;

use App\Enums\BusinessUnit;
use App\Enums\ProjectStatus;
use App\Enums\ProjectVisibility;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Resources\Projects\Schemas\ProjectForm;
use App\Models\PermissionGroup;
use App\Models\Project;
use App\Models\ProjectArea;
use App\Models\ProjectRevision;
use App\Models\Team;
use App\Models\User;
use App\Services\ArchivedProjectDeletionService;
use App\Services\ProjectCoverUpdater;
use App\Services\ProjectOwnershipService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Enums\RecordCheckboxPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ProjectsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->selectable(fn (): bool => auth()->user()?->can('projects.update-details') ?? false)
            ->selectCurrentPageOnly()
            ->recordCheckboxPosition(RecordCheckboxPosition::AfterCells)
            ->recordActionsPosition(RecordActionsPosition::AfterColumns)
            ->toolbarActions([
                BulkAction::make('applyProjectBulkAction')
                    ->label('Apply')
                    ->extraAttributes(['class' => 'project-bulk-apply-toolbar'])
                    ->visible(fn (ListProjects $livewire): bool => filled($livewire->bulkProjectAction)
                        && (auth()->user()?->can('projects.update-details') ?? false))
                    ->modalHidden(fn (ListProjects $livewire): bool => $livewire->bulkProjectAction === 'archive')
                    ->modalHeading(fn (ListProjects $livewire): string => match ($livewire->bulkProjectAction) {
                        'owner' => 'Change owner',
                        'status' => 'Change status',
                        'visibility' => 'Change visibility',
                        default => 'Bulk action',
                    })
                    ->schema(fn (ListProjects $livewire): array => self::bulkActionSchema($livewire->bulkProjectAction))
                    ->action(function (BulkAction $action, Collection $records, array $data, ListProjects $livewire): void {
                        $operation = $livewire->bulkProjectAction;

                        try {
                            self::applyBulkAction($records, $operation, $data);
                        } catch (AuthorizationException $exception) {
                            self::showBulkActionProblem($action, $livewire, $operation, 'Some selected projects belong to someone else. Only the current owner can reassign a project. No projects were changed.');
                        } catch (ValidationException $exception) {
                            if ($operation !== 'owner' || ! array_key_exists('new_owner_ids', $exception->errors())) {
                                throw $exception;
                            }

                            self::showBulkActionProblem($action, $livewire, $operation, 'Choose a different owner. No projects were changed.');
                        } catch (ModelNotFoundException $exception) {
                            self::showBulkActionProblem($action, $livewire, $operation, 'A selected project is no longer available. Refresh the list and try again. No projects were changed.');
                        } catch (HttpExceptionInterface $exception) {
                            if ($exception->getStatusCode() !== 403) {
                                throw $exception;
                            }

                            self::showBulkActionProblem($action, $livewire, $operation, 'Some selected projects cannot be changed because they are archived, locked or you no longer have permission. No projects were changed.');
                        }

                        $livewire->deselectAllTableRecords();
                    }),
            ])
            ->columns([
                IconColumn::make('salesforce_project')
                    ->label('')
                    ->icon(fn (bool $state): string => $state ? 'heroicon-o-cloud' : 'heroicon-o-folder')
                    ->color(fn (bool $state, Project $record): string => ! $state ? 'gray' : (($record->currentSalesforceStatus()['won'] ?? false) ? 'success' : 'info'))
                    ->tooltip(fn (bool $state, Project $record): string => ! $state ? 'Standard project' : self::salesforceStatusTooltip($record))
                    ->width('2rem'),

                TextColumn::make('reference_number')
                    ->label('Reference')
                    ->placeholder('–')
                    ->searchable()
                    ->sortable()
                    ->width('5.25rem')
                    ->extraCellAttributes(['style' => 'white-space: nowrap;'])
                    ->extraHeaderAttributes(['style' => 'white-space: nowrap;']),

                TextColumn::make('name')
                    ->label('Project Name')
                    ->searchable()
                    ->sortable()
                    ->limit(42)
                    ->tooltip(fn ($record): ?string => $record->name)
                    ->url(fn ($record) => ProjectResource::getUrl('view', ['record' => $record]))
                    ->grow()
                    ->lineClamp(1)
                    ->extraCellAttributes(['style' => 'min-width: 0; white-space: nowrap;'])
                    ->extraHeaderAttributes(['style' => 'white-space: nowrap;']),

                TextColumn::make('customer_name')
                    ->label('Customer')
                    ->searchable()
                    ->sortable()
                    ->formatStateUsing(fn (?string $state): string => $state && mb_strlen($state) > 30 ? mb_substr($state, 0, 30).'...' : (string) $state)
                    ->tooltip(fn ($record): ?string => $record->customer_name && mb_strlen($record->customer_name) > 30 ? $record->customer_name : null)
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('user.name')
                    ->label('Owner')
                    ->placeholder('–')
                    ->searchable()
                    ->tooltip(fn ($record): ?string => $record->user?->email)
                    ->limit(18)
                    ->lineClamp(1)
                    ->width('7.25rem')
                    ->extraCellAttributes(['style' => 'white-space: nowrap;'])
                    ->extraHeaderAttributes(['style' => 'white-space: nowrap;']),

                TextColumn::make('user.permissionGroup.name')
                    ->label('User Group')
                    ->placeholder('–')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('date')
                    ->label('Date')
                    ->date('d M Y')
                    ->sortable()
                    ->width('6rem')
                    ->extraCellAttributes(['style' => 'white-space: nowrap;'])
                    ->extraHeaderAttributes(['style' => 'white-space: nowrap;']),

                TextColumn::make('revision')
                    ->label('Rev')
                    ->formatStateUsing(fn (int $state): string => ProjectRevision::labelForNumber($state))
                    ->badge()
                    ->color('gray')
                    ->width('3rem'),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (ProjectStatus $state): string => $state->label())
                    ->color(fn (ProjectStatus $state): string => $state->color())
                    ->sortable()
                    ->width('5.25rem'),

                TextColumn::make('visibility')
                    ->label('Visibility')
                    ->badge()
                    ->formatStateUsing(fn (ProjectVisibility $state, Project $record): string => $state === ProjectVisibility::Team
                        ? ($record->team?->name ?? $state->label())
                        : $state->label())
                    ->icon(fn (ProjectVisibility $state): string => match ($state) {
                        ProjectVisibility::Open => 'heroicon-o-globe-alt',
                        ProjectVisibility::Private => 'heroicon-o-lock-closed',
                        ProjectVisibility::Team => 'heroicon-o-user-group',
                    })
                    ->color(fn (ProjectVisibility $state): string => $state->color())
                    ->sortable()
                    ->limit(18)
                    ->tooltip(fn (Project $record): ?string => $record->visibility === ProjectVisibility::Team
                        ? $record->team?->name
                        : null)
                    ->width('7rem')
                    ->extraCellAttributes(['style' => 'white-space: nowrap;'])
                    ->extraHeaderAttributes(['style' => 'white-space: nowrap;']),

                TextColumn::make('business_unit')
                    ->label('Business Unit')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('last_edited_at')
                    ->label('Last Edited')
                    ->since()
                    ->sortable()
                    ->placeholder('Never')
                    ->tooltip(fn ($record): ?string => $record->last_edited_at
                        ? $record->last_edited_at->format('M d Y H:i').($record->lastEditor ? ' by '.$record->lastEditor->name : '')
                        : null
                    )
                    ->width('6.25rem')
                    ->extraCellAttributes(['style' => 'white-space: nowrap;'])
                    ->extraHeaderAttributes(['style' => 'white-space: nowrap;']),

                TextColumn::make('active_viewers')
                    ->label('')
                    ->getStateUsing(function (Project $record): ?string {
                        $viewers = $record->activeViewers;
                        if ($viewers->isEmpty()) {
                            return null;
                        }
                        $names = $viewers->map(fn ($u) => $u->name ?? $u->email);
                        $count = $names->count();
                        if ($count === 1) {
                            return $names->first().' is viewing this project';
                        }
                        if ($count === 2) {
                            return $names->first().' and '.$names->last().' are viewing this project';
                        }
                        $listed = $names->take(2)->implode(', ');

                        return $listed.' and '.($count - 2).' other'.($count > 3 ? 's' : '').' are viewing this project';
                    })
                    ->icon(fn (?string $state): string => $state ? 'heroicon-o-users' : '')
                    ->color('info')
                    ->formatStateUsing(fn (): string => '')
                    ->tooltip(fn (?string $state): ?string => $state)
                    ->width('2rem'),
            ])
            ->filters([
                TernaryFilter::make('salesforce_project')
                    ->label('Project Type')
                    ->trueLabel('Salesforce')
                    ->falseLabel('Standard'),

                SelectFilter::make('status')
                    ->label('Status')
                    ->options(fn (): array => collect(ProjectStatus::cases())
                        ->mapWithKeys(fn (ProjectStatus $status): array => [$status->value => $status->label()])
                        ->all()
                    )
                    ->multiple()
                    ->query(function (Builder $query, array $data): Builder {
                        $statuses = collect($data['values'] ?? [])
                            ->filter(fn (?string $status): bool => filled($status))
                            ->all();

                        if ($statuses === []) {
                            return $query->where('status', '!=', ProjectStatus::Archived->value);
                        }

                        return $query->whereIn('status', $statuses);
                    }),

                SelectFilter::make('business_unit')
                    ->label('Business Unit')
                    ->options(fn (): array => array_intersect_key(BusinessUnit::options(), array_flip(auth()->user()?->business_units ?? [])))
                    ->multiple(),

                SelectFilter::make('team')
                    ->label('Team')
                    ->multiple()
                    ->options(fn (): array => Team::query()
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all()
                    )
                    ->query(function (Builder $query, array $data): Builder {
                        $teamIds = collect($data['values'] ?? [])
                            ->filter(fn (mixed $teamId): bool => filled($teamId))
                            ->map(fn (mixed $teamId): int => (int) $teamId)
                            ->all();

                        if ($teamIds === []) {
                            return $query;
                        }

                        return $query
                            ->where('visibility', ProjectVisibility::Team)
                            ->whereIn('team_id', $teamIds);
                    }),

                SelectFilter::make('user_group')
                    ->label('User Group')
                    ->options(fn (): array => PermissionGroup::query()
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all()
                    )
                    ->query(function (Builder $query, array $data): Builder {
                        $groupId = $data['value'] ?? null;

                        if (blank($groupId)) {
                            return $query;
                        }

                        return $query->whereHas(
                            'user',
                            fn (Builder $query): Builder => $query->where('permission_group_id', $groupId),
                        );
                    }),
            ])
            ->persistFiltersInSession()
            ->actions([
                ProjectCoverUpdater::configureConfirmation(EditAction::make('editProject'))
                    ->label('Details')
                    ->icon('heroicon-o-pencil')
                    ->iconButton()
                    ->tooltip(fn (Project $record): string => ProjectForm::projectDetailsAreReadOnly($record) ? 'View project details' : 'Edit project details')
                    ->color('gray')
                    ->form(fn (Schema $schema): Schema => ProjectForm::configure($schema))
                    ->slideOver()
                    ->visible(fn (Project $record): bool => $record->status !== ProjectStatus::Archived
                        && (auth()->user()?->can('projects.update-details') ?? false))
                    ->modalSubmitAction(fn (Action $action, Project $record): Action|false => ProjectForm::projectDetailsAreReadOnly($record) ? false : $action)
                    ->modalCancelActionLabel(fn (Project $record): string => ProjectForm::projectDetailsAreReadOnly($record) ? 'Close' : 'Cancel')
                    ->using(function (Project $record, array $data, array $arguments): void {
                        abort_if(ProjectForm::projectDetailsAreReadOnly($record), 403, 'Approved revisions are locked against editing.');

                        app(ProjectCoverUpdater::class)->save($record, $data, (bool) ($arguments['cover_confirmed'] ?? false), (bool) ($arguments['include_cover_overrides'] ?? false));
                    }),

                Action::make('deleteArchived')
                    ->label('Delete archived project permanently')
                    ->icon('heroicon-o-trash')
                    ->iconButton()
                    ->color('danger')
                    ->tooltip('Delete archived project permanently')
                    ->visible(fn (Project $record): bool => $record->status === ProjectStatus::Archived
                        && (auth()->user()?->can('projects.delete-archived') ?? false))
                    ->requiresConfirmation()
                    ->modalHeading('Delete archived project permanently?')
                    ->modalDescription('This permanently deletes the project, all revisions, areas, lines, document packs and associated project data and files. This cannot be undone.')
                    ->modalSubmitActionLabel('Yes, delete permanently')
                    ->action(function (Project $record): void {
                        app(ArchivedProjectDeletionService::class)->delete($record, auth()->user());
                    }),

                Action::make('duplicate')
                    ->icon('heroicon-o-document-duplicate')
                    ->iconButton()
                    ->tooltip('Copy project')
                    ->visible(fn (): bool => (auth()->user()?->can('projects.create') ?? false)
                        && (auth()->user()?->can('projects.create-non-salesforce') ?? false))
                    ->action(function (Project $record): void {
                        abort_unless(auth()->user()?->can('projects.create')
                            && auth()->user()?->can('projects.create-non-salesforce'), 403);

                        $attributes = $record->only([
                            'user_id', 'name', 'customer_name', 'contractor', 'site_location',
                            'owner_email', 'created_by_email', 'department', 'date', 'revision',
                            'visibility', 'team_id', 'status', 'branch_name', 'business_unit', 'cover_percentage',
                            'cover_1', 'cover_2', 'cover_3', 'value',
                            'quote_notes', 'internal_notes', 'general_notes',
                        ]);

                        $attributes['name'] = $record->name.' - Copy';
                        $attributes['reference_number'] = null;
                        $attributes['revision'] = 1;

                        // withoutEvents prevents the booted hook from auto-creating a revision+area
                        $copy = Project::withoutEvents(fn (): Project => Project::create($attributes));

                        // Manually create the initial revision for the copied project
                        $newRevision = ProjectRevision::create([
                            'project_id' => $copy->id,
                            'revision_number' => 1,
                            'created_by' => auth()->id(),
                        ]);

                        // Copy areas + lines from the source project's active revision
                        $sourceRevisionId = $record->active_revision_id;
                        $sourceAreas = $sourceRevisionId
                            ? ProjectArea::where('project_revision_id', $sourceRevisionId)
                                ->with('lines')
                                ->orderBy('sort_order')
                                ->get()
                            : collect();

                        foreach ($sourceAreas as $area) {
                            $newArea = ProjectArea::create([
                                'project_id' => $copy->id,
                                'project_revision_id' => $newRevision->id,
                                'name' => $area->name,
                                'sort_order' => $area->sort_order,
                            ]);

                            foreach ($area->lines as $line) {
                                $newArea->lines()->create($line->only([
                                    'product_id', 'code', 'ref', 'description', 'qty', 'qty_is_each',
                                    'type', 'unit_price', 'cover_1', 'cover_2', 'cover_3',
                                    'notes', 'status', 'sort_order',
                                ]));
                            }
                        }

                        // Set the active revision on the copied project
                        $copy->updateQuietly(['active_revision_id' => $newRevision->id]);
                        $copy->syncStatusFromActiveRevision();
                    }),

                ActionGroup::make([
                    Action::make('restore')
                        ->label('Restore')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('success')
                        ->visible(fn (Project $record): bool => $record->status === ProjectStatus::Archived
                            && (auth()->user()?->can('projects.update-details') ?? false))
                        ->action(function (Project $record): void {
                            abort_unless(auth()->user()?->can('projects.update-details'), 403);
                            abort_unless($record->status === ProjectStatus::Archived, 409, 'Only archived projects can be restored.');

                            $record->update(['status' => ProjectStatus::InProgress]);
                        }),

                    Action::make('archive')
                        ->label('Archive')
                        ->icon('heroicon-o-archive-box')
                        ->color('warning')
                        ->visible(fn (Project $record): bool => $record->status !== ProjectStatus::Archived
                            && (auth()->user()?->can('projects.update-details') ?? false))
                        ->action(function (Project $record): void {
                            abort_unless(auth()->user()?->can('projects.update-details'), 403);
                            abort_if($record->status === ProjectStatus::Archived, 409, 'This project is already archived.');

                            $record->update(['status' => ProjectStatus::Archived]);
                        }),

                    Action::make('delete')
                        ->label('Delete permanently')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->visible(fn (Project $record): bool => $record->status !== ProjectStatus::Archived
                            && (auth()->user()?->can('projects.delete-permanently') ?? false))
                        ->modalHeading('Delete project permanently?')
                        ->modalDescription('This will permanently delete the project and all its areas and lines. This cannot be undone.')
                        ->modalSubmitActionLabel('Yes, delete permanently')
                        ->action(function (Project $record): void {
                            abort_unless(auth()->user()?->can('projects.delete-permanently'), 403);
                            abort_if($record->status === ProjectStatus::Archived, 409, 'Archived projects must be restored before permanent deletion.');

                            $record->delete();
                        }),
                ])
                    ->icon(fn (Project $record): string => $record->status === ProjectStatus::Archived
                        ? 'heroicon-o-arrow-uturn-left'
                        : 'heroicon-o-trash')
                    ->color(fn (Project $record): string => $record->status === ProjectStatus::Archived ? 'success' : 'gray')
                    ->tooltip(fn (Project $record): string => $record->status === ProjectStatus::Archived ? 'Restore' : 'Delete / Archive')
                    ->visible(fn (Project $record): bool => $record->status === ProjectStatus::Archived
                        ? (auth()->user()?->can('projects.update-details') ?? false)
                        : ((auth()->user()?->can('projects.update-details') ?? false)
                            || (auth()->user()?->can('projects.delete-permanently') ?? false))),
            ])
            ->defaultSort('created_at', 'desc')
            ->poll('60s')
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['activeViewers', 'lastEditor', 'team', 'user.permissionGroup'])
            );
    }

    private static function salesforceStatusTooltip(Project $project): string
    {
        $status = $project->currentSalesforceStatus();
        if ($status === null) {
            return 'Salesforce project · Status not yet checked';
        }

        $label = ($status['won'] ?? false) ? 'Won' : (($status['closed'] ?? false) ? 'Closed' : 'Open');
        $stage = auth()->user()?->can('salesforce.view') ? ($status['stage'] ?? '') : '';
        $checkedAt = $status['checked_at'] ?? null;

        return 'Salesforce project · '.$label.($stage ? ' · '.$stage : '').($checkedAt ? ' · Checked '.Carbon::parse($checkedAt)->diffForHumans() : '');
    }

    private static function showBulkActionProblem(BulkAction $action, ListProjects $livewire, string $operation, string $message): never
    {
        $field = match ($operation) {
            'owner' => 'owner_id',
            'status' => 'status',
            'visibility' => 'visibility',
            default => null,
        };

        if ($field !== null) {
            $actionIndex = count($livewire->mountedActions) - 1;
            $livewire->addError("mountedActions.{$actionIndex}.data.{$field}", $message);
            $action->halt();
        }

        Notification::make()->warning()->title('Projects could not be updated')->body($message)->send();
        $action->halt();
    }

    /** @return array<int, Select> */
    public static function bulkActionSchema(string $action): array
    {
        return match ($action) {
            'owner' => [Select::make('owner_id')->label('New owner')->options(ProjectForm::reassignmentUserOptions())->searchable()->required()],
            'status' => [Select::make('status')->label('Status')->options(self::bulkStatusOptions())->required()],
            'visibility' => [Select::make('visibility')->label('Visibility')->options(self::bulkVisibilityOptions())->required()],
            default => [],
        };
    }

    /** @return array<string, string> */
    public static function bulkStatusOptions(): array
    {
        $options = [ProjectStatus::Draft->value => 'Draft', ProjectStatus::InProgress->value => 'In Progress'];
        if (auth()->user()?->can('projects.mark-design-complete')) {
            $options[ProjectStatus::DesignComplete->value] = 'Design Complete';
        }

        return $options;
    }

    /** @return array<string, string> */
    public static function bulkVisibilityOptions(): array
    {
        $options = [ProjectVisibility::Open->value => 'Open', ProjectVisibility::Private->value => 'Private'];
        foreach (auth()->user()?->teams()->orderBy('name')->pluck('name', 'teams.id') ?? [] as $id => $name) {
            $options['team:'.$id] = 'Team: '.$name;
        }

        return $options;
    }

    /** @param array<string, mixed> $data */
    public static function applyBulkAction(Collection $records, string $action, array $data): void
    {
        $actor = auth()->user();
        abort_unless($actor?->can('projects.update-details'), 403);
        abort_unless(in_array($action, ['archive', 'owner', 'status', 'visibility'], true) && $records->isNotEmpty(), 403);

        if ($action === 'status' && ! array_key_exists((string) ($data['status'] ?? ''), self::bulkStatusOptions())) {
            throw ValidationException::withMessages(['status' => 'Select an available status.']);
        }
        if ($action === 'visibility' && ! array_key_exists((string) ($data['visibility'] ?? ''), self::bulkVisibilityOptions())) {
            throw ValidationException::withMessages(['visibility' => 'Select an available visibility.']);
        }
        if ($action === 'owner' && (! isset($data['owner_id']) || ! User::query()->whereKey($data['owner_id'])->exists())) {
            throw ValidationException::withMessages(['owner_id' => 'Select an available owner.']);
        }

        DB::transaction(function () use ($records, $action, $data, $actor): void {
            foreach ($records as $record) {
                $project = ProjectResource::getEloquentQuery()->lockForUpdate()->findOrFail($record->getKey());
                if ($action !== 'archive') {
                    abort_if($project->status === ProjectStatus::Archived || ProjectForm::projectDetailsAreReadOnly($project), 403, 'Archived projects and approved revisions cannot be edited.');
                }
                match ($action) {
                    'archive' => $project->update(['status' => ProjectStatus::Archived]),
                    'owner' => app(ProjectOwnershipService::class)->reassign($project, $actor, (int) $data['owner_id']),
                    'status' => $project->update(['status' => $data['status']]),
                    'visibility' => $project->update(str_starts_with($data['visibility'], 'team:')
                        ? ['visibility' => ProjectVisibility::Team, 'team_id' => (int) substr($data['visibility'], 5)]
                        : ['visibility' => $data['visibility'], 'team_id' => null]),
                };
            }
        });
    }
}
