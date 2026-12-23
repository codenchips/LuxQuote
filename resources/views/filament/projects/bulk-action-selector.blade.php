@if (auth()->user()?->can('projects.update-details'))
    <style>
        .fi-resource-projects .fi-ta-selection-indicator-actions-ctn,
        .fi-resource-projects .fi-ta-header-ctn .project-bulk-apply-toolbar {
            display: none;
        }
    </style>
    <div style="display: flex; align-items: center; gap: 0.75rem;">
        <x-filament::button
            x-cloak
            x-show="$wire.bulkProjectAction && getSelectedRecordsCount()"
            x-on:click="mountAction('applyProjectBulkAction', {}, { table: true, bulk: true })"
        >
            Apply
        </x-filament::button>
        <label for="project-bulk-action" class="sr-only">Bulk action</label>
        <x-filament::input.wrapper>
            <x-filament::input.select id="project-bulk-action" wire:model.live="bulkProjectAction">
                <option value="">Choose a bulk action</option>
                <option value="archive">Archive</option>
                <option value="owner">Change Owner</option>
                <option value="status">Change Status</option>
                <option value="visibility">Change Visibility</option>
            </x-filament::input.select>
        </x-filament::input.wrapper>
    </div>
@endif
