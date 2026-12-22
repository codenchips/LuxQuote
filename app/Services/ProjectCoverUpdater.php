<?php

namespace App\Services;

use App\Enums\ProjectRevisionStatus;
use App\Filament\Resources\Projects\Schemas\ProjectForm;
use App\Models\Project;
use App\Models\ProjectLine;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\ToggleButtons;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class ProjectCoverUpdater
{
    private const COVER_FIELDS = ['has_cover', 'cover_direction', 'cover_1', 'cover_2', 'cover_3'];

    public static function configureConfirmation(EditAction $action): EditAction
    {
        return $action
            ->registerModalActions([
                Action::make('confirmCoverChanges')
                    ->requiresConfirmation()
                    ->modalHeading('Apply new cover values to all existing lines?')
                    ->modalDescription('Choose whether values that differ from the current project cover should be overwritten.')
                    ->schema([
                        ToggleButtons::make('override_treatment')
                            ->label('Existing line cover overrides')
                            ->options(['exclude' => 'Keep overrides', 'include' => 'Replace overrides'])
                            ->default('exclude')
                            ->in(['exclude', 'include'])
                            ->required()
                            ->grouped(),
                    ])
                    ->modalSubmitActionLabel('Apply cover')
                    ->modalCancelActionLabel('Cancel')
                    ->cancelParentActionsOnClose()
                    ->action(function (array $data, Component $livewire): void {
                        $livewire->unmountAction(false);
                        $livewire->callMountedAction([
                            'cover_confirmed' => true,
                            'include_cover_overrides' => $data['override_treatment'] === 'include',
                        ]);
                    }),
            ])
            ->before(function (Action $action, Project $record, array $data, array $arguments, Component $livewire): void {
                $data = ProjectForm::normaliseVisibilityData($data, $record);

                if (! ($arguments['cover_confirmed'] ?? false) && self::needsConfirmation($record, $data)) {
                    $livewire->mountAction('confirmCoverChanges');
                    $action->halt();
                }
            });
    }

    /** @param array<string, mixed> $data */
    public static function hasCoverChanged(Project $project, array $data): bool
    {
        foreach (self::COVER_FIELDS as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $old = $project->getAttribute($field);
            $new = $data[$field];
            if (in_array($field, ['cover_1', 'cover_2', 'cover_3'], true)) {
                if (($old === null || $old === '') !== ($new === null || $new === '') || ($old !== null && $old !== '' && (float) $old !== (float) $new)) {
                    return true;
                }
            } elseif ($field === 'has_cover' ? (bool) $old !== (bool) $new : (string) $old !== (string) $new) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $data */
    public static function needsConfirmation(Project $project, array $data): bool
    {
        return self::hasCoverChanged($project, $data) && self::lines($project)->exists();
    }

    /** @param array<string, mixed> $data */
    public function save(Project $project, array $data, bool $confirmed, bool $includeOverrides = true): void
    {
        DB::transaction(function () use ($project, $data, $confirmed, $includeOverrides): void {
            $lockedProject = Project::query()->lockForUpdate()->findOrFail($project->getKey());
            abort_unless(auth()->user()?->can('projects.update-details'), 403);
            abort_if(ProjectForm::projectDetailsAreReadOnly($lockedProject), 403, 'Approved revisions are locked against editing.');
            $data = ProjectForm::normaliseVisibilityData($data + [
                'visibility' => $lockedProject->visibility,
                'team_id' => $lockedProject->team_id,
            ], $lockedProject);
            $changed = self::hasCoverChanged($lockedProject, $data);
            if ($changed) {
                abort_unless(auth()->user()?->can('pricing.view') && auth()->user()?->can('cover.update'), 403);
                abort_if(self::needsConfirmation($lockedProject, $data) && ! $confirmed, 403, 'Confirm the cover update first.');
            }

            $previousCover = $lockedProject->only(['cover_1', 'cover_2', 'cover_3']);
            $lockedProject->update($data);

            if ($changed) {
                $this->applyToLines($lockedProject, $includeOverrides, $previousCover);
            }
        });

        $project->refresh();
    }

    /** @param array<string, mixed> $previousCover */
    public function applyToLines(Project $project, bool $includeOverrides = true, array $previousCover = []): void
    {
        abort_unless(auth()->user()?->can('projects.update-details'), 403);
        abort_unless(auth()->user()?->can('pricing.view') && auth()->user()?->can('cover.update'), 403);
        $revision = $project->activeRevision;
        abort_if($revision?->status === ProjectRevisionStatus::Approved, 403, 'Approved revisions are locked against editing.');
        self::lines($project)->each(function (ProjectLine $line) use ($project, $includeOverrides, $previousCover): void {
            $values = [];
            foreach (['cover_1', 'cover_2', 'cover_3'] as $field) {
                $lineValue = $line->{$field};
                $previousValue = $previousCover[$field] ?? null;
                $isOverride = $lineValue !== null && ($previousValue === null || (float) $lineValue !== (float) $previousValue);

                if ($includeOverrides || ! $isOverride) {
                    $values[$field] = $project->has_cover ? $project->{$field} : null;
                }
            }
            $line->update($values);
        });
        $revision?->invalidateValidation();
    }

    private static function lines(Project $project): Builder
    {
        return ProjectLine::query()->whereHas('area', fn ($query) => $query
            ->where('project_id', $project->getKey())
            ->where('project_revision_id', $project->active_revision_id));
    }
}
