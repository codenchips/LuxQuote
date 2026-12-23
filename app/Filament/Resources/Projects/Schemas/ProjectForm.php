<?php

namespace App\Filament\Resources\Projects\Schemas;

use App\Enums\BusinessUnit;
use App\Enums\ProjectRevisionStatus;
use App\Enums\ProjectVisibility;
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Project;
use App\Models\SalesforceCustomerDefault;
use App\Models\User;
use App\Services\ProjectNameFormatter;
use App\Services\ProjectOwnershipService;
use App\Services\SalesforceProjectRefreshService;
use App\Services\SalesforceService;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\RawJs;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProjectForm
{
    private const MaxProjectValue = 999999999.99;

    public static function configure(Schema $schema, bool $forceReadOnly = false): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Toggle::make('salesforce_project')
                    ->label('Salesforce Project')
                    ->live()
                    ->default(true)
                    ->visible(fn (): bool => auth()->user()?->can('projects.create-non-salesforce') ?? false)
                    ->dehydratedWhenHidden()
                    ->afterStateUpdated(function (bool $state, Set $set): void {
                        if ($state) {
                            self::clearSalesforceSelection($set);
                        }
                    })
                    ->disabled(fn (?Project $record): bool => $record !== null),

                Flex::make([
                    TextInput::make('name')
                        ->label('Project Name')
                        ->placeholder('e.g. Office Fit-Out 2026')
                        ->live()
                        ->required()
                        ->maxLength(255)
                        ->unique(ignoreRecord: true)
                        ->validationMessages([
                            'unique' => 'A project with this project name already exists.',
                        ])
                        ->hidden(fn (Get $get, ?Project $record): bool => $get('salesforce_project') === true && $record === null)
                        ->readOnly(fn (Get $get, ?Project $record): bool => $get('salesforce_project') === true || self::projectDetailsAreReadOnly($record, $forceReadOnly)),
                    Actions::make([
                        Action::make('refreshSalesforceProject')
                            ->label('Refresh')
                            ->icon('heroicon-o-arrow-path')
                            ->color('gray')
                            ->tooltip('Fetch Salesforce details and choose which fields to replace.')
                            ->modalHeading('Choose Salesforce details to refresh')
                            ->modalDescription('Select the fields to replace. Unselected fields will stay unchanged. Nothing is pushed to Salesforce.')
                            ->modalSubmitActionLabel('Apply selected fields')
                            ->schema([
                                Hidden::make('refresh_token')->required(),
                                CheckboxList::make('selected_fields')
                                    ->label('Fields to replace')
                                    ->options(fn (Get $get, Project $record): array => array_diff_key(app(SalesforceProjectRefreshService::class)
                                        ->fieldLabels($record, (string) $get('refresh_token')), array_flip(SalesforceProjectRefreshService::COVER_FIELDS)))
                                    ->descriptions(fn (Get $get, Project $record): array => array_diff_key(app(SalesforceProjectRefreshService::class)
                                        ->fieldDescriptions($record, (string) $get('refresh_token')), array_flip(SalesforceProjectRefreshService::COVER_FIELDS)))
                                    ->bulkToggleable()
                                    ->columns(['default' => 1, 'sm' => 2])
                                    ->helperText('Only selected fields will be replaced. Cover is selected separately below.'),
                                ToggleButtons::make('refresh_cover')
                                    ->label('Refresh cover values too?')
                                    ->options(['yes' => 'Yes', 'no' => 'No'])
                                    ->default('no')
                                    ->required()
                                    ->grouped()
                                    ->helperText(fn (Get $get, Project $record): string => 'Choosing Yes applies the Salesforce cover values to existing lines in the current revision. '.collect(app(SalesforceProjectRefreshService::class)
                                        ->fieldDescriptions($record, (string) $get('refresh_token')))
                                        ->only(SalesforceProjectRefreshService::COVER_FIELDS)
                                        ->map(fn (string $description, string $field): string => str($field)->replace('_', ' ')->title().': '.$description)
                                        ->implode(' | '))
                                    ->visible(fn (Get $get, Project $record): bool => count(array_intersect(array_keys(app(SalesforceProjectRefreshService::class)
                                        ->fieldLabels($record, (string) $get('refresh_token'))), SalesforceProjectRefreshService::COVER_FIELDS)) > 0),
                            ])
                            ->fillForm(function (Action $action, Project $record): array {
                                $result = app(SalesforceProjectRefreshService::class)->preview($record);

                                if (! $result['success']) {
                                    Notification::make()->danger()->title('Salesforce refresh failed')->body($result['message'])->send();
                                    $action->halt();
                                }

                                return [
                                    'refresh_token' => $result['token'],
                                    'selected_fields' => [],
                                ];
                            })
                            ->visible(fn (?Project $record): bool => $record !== null
                                && $record->salesforce_project
                                && ! self::projectDetailsAreReadOnly($record, $forceReadOnly)
                                && filled($record->salesforce_id)
                                && (auth()->user()?->can('projects.update-details') ?? false))
                            ->action(function (array $data, ?Project $record, Set $set): void {
                                abort_unless(auth()->user()?->can('projects.update-details'), 403);
                                abort_if($record === null || ! $record->salesforce_project || blank($record->salesforce_id), 404);

                                $refreshCover = ($data['refresh_cover'] ?? 'no') === 'yes';
                                $selectedFields = array_values(array_diff($data['selected_fields'] ?? [], SalesforceProjectRefreshService::COVER_FIELDS));
                                if ($refreshCover) {
                                    $selectedFields = array_merge($selectedFields, array_values(array_intersect(
                                        array_keys(app(SalesforceProjectRefreshService::class)->fieldLabels($record, (string) $data['refresh_token'])),
                                        SalesforceProjectRefreshService::COVER_FIELDS,
                                    )));
                                }

                                $result = app(SalesforceProjectRefreshService::class)->refresh(
                                    $record,
                                    (string) $data['refresh_token'],
                                    $selectedFields,
                                    $refreshCover,
                                );

                                if (! $result['success']) {
                                    Notification::make()
                                        ->danger()
                                        ->title('Salesforce refresh failed')
                                        ->body($result['message'])
                                        ->send();

                                    return;
                                }

                                $record->refresh();

                                foreach (array_keys($result['attributes'] ?? []) as $field) {
                                    if ($field === 'owner_name') {
                                        continue;
                                    }

                                    $set($field, $record->getAttribute($field));
                                }

                                Notification::make()
                                    ->success()
                                    ->title('Salesforce details refreshed')
                                    ->body($result['message'])
                                    ->send();
                            }),
                    ])
                        ->key('salesforceRefreshActions')
                        ->alignEnd()
                        ->grow(false)
                        ->visible(fn (?Project $record): bool => $record !== null
                            && $record->salesforce_project
                            && ! self::projectDetailsAreReadOnly($record, $forceReadOnly)
                            && filled($record->salesforce_id)
                            && (auth()->user()?->can('projects.update-details') ?? false)),
                ])
                    ->from('sm')
                    ->verticallyAlignEnd()
                    ->hidden(fn (Get $get, ?Project $record): bool => $get('salesforce_project') === true && $record === null)
                    ->columnSpanFull(),

                Select::make('salesforce_id')
                    ->label('Project Name')
                    ->placeholder('Type to search Salesforce projects...')
                    ->required(fn (Get $get, ?Project $record): bool => $record === null && (bool) $get('salesforce_project'))
                    ->searchable()
                    ->getSearchResultsUsing(
                        fn (string $search): array => app(SalesforceService::class)->searchOpportunities($search)
                    )
                    ->getOptionLabelUsing(function (?string $value): ?string {
                        if (blank($value)) {
                            return null;
                        }

                        $record = app(SalesforceService::class)->getOpportunityById($value);

                        return $record ? $record['Name'] : null;
                    })
                    ->live()
                    ->afterStateUpdated(function (?string $state, Set $set): void {
                        self::selectSalesforceOpportunity($state, $set);
                    })
                    ->visible(fn (Get $get, ?Project $record): bool => $get('salesforce_project') === true && $record === null)
                    ->columnSpanFull(),

                Select::make('salesforce_reference_id')
                    ->label('Reference Number')
                    ->placeholder('Type to search Salesforce project references...')
                    ->searchable()
                    ->getSearchResultsUsing(
                        fn (string $search): array => app(SalesforceService::class)->searchOpportunitiesByReference($search)
                    )
                    ->getOptionLabelUsing(function (?string $value): ?string {
                        if (blank($value)) {
                            return null;
                        }

                        $record = app(SalesforceService::class)->getOpportunityById($value);

                        return $record ? self::salesforceSelectedReferenceLabel($record) : null;
                    })
                    ->live()
                    ->afterStateUpdated(function (?string $state, Set $set): void {
                        self::selectSalesforceOpportunity($state, $set);
                    })
                    ->visible(fn (Get $get, ?Project $record): bool => $get('salesforce_project') === true
                        && $record === null
                        && blank($get('salesforce_id')))
                    ->dehydrated(false),

                Html::make(<<<'HTML'
                    <div
                        wire:loading.delay
                        wire:loading.class.remove="hidden"
                        wire:loading.class="flex"
                        class="hidden items-center justify-end gap-2 text-sm text-gray-500 dark:text-gray-400"
                    >
                        <span class="h-4 w-4 animate-spin rounded-full border-2 border-warning-500 border-t-transparent"></span>
                        <span>Fetching Salesforce project...</span>
                    </div>
                    HTML)
                    ->columnSpanFull()
                    ->visible(fn (Get $get, ?Project $record): bool => $record === null && $get('salesforce_project') === true),

                Hidden::make('salesforce_pending_data'),

                Actions::make([
                    Action::make('confirm_salesforce')
                        ->label('Confirm & Populate Form')
                        ->color('warning')
                        ->icon('heroicon-o-check-circle')
                        ->action(function (Get $get, Set $set): void {
                            $raw = $get('salesforce_pending_data');

                            if (blank($raw)) {
                                Notification::make()
                                    ->warning()
                                    ->title('Salesforce project details were not loaded')
                                    ->body('Select the Salesforce project again. If this repeats, check the Salesforce field permissions for the integration user.')
                                    ->send();

                                return;
                            }

                            $data = json_decode($raw, true);

                            if (! is_array($data)) {
                                Notification::make()
                                    ->warning()
                                    ->title('Salesforce project details were not loaded')
                                    ->body('The selected Salesforce project returned an unexpected response. Select it again and try once more.')
                                    ->send();

                                return;
                            }

                            $set('reference_number', $data['Project_Reference_Number__c'] ?? '');
                            $set('customer_name', $data['Miscellaneous_Customer_Name__c'] ?? $data['Account']['Name'] ?? $data['Name'] ?? '');
                            $set('owner_email', str_replace('.invalid', '', $data['Owner']['Email'] ?? ''));
                            $set('branch_name', data_get($data, 'CEF_Branch__r.Name'));
                            $hasSalesforceCover = filled($data['CEF_Cover__c'] ?? null);
                            $set('has_cover', $hasSalesforceCover);
                            $set('cover_direction', 'added');
                            $set('cover_1', $hasSalesforceCover ? $data['CEF_Cover__c'] : null);
                            $set('cover_2', $hasSalesforceCover ? '5.00' : null);
                            $set('cover_3', $hasSalesforceCover ? '0.00' : null);
                            $opportunity = app(SalesforceService::class)->getOpportunityById((string) $get('salesforce_id'));
                            if (filled($opportunity['AccountId'] ?? null)) {
                                $set('has_cover', true);
                                foreach (SalesforceCustomerDefault::coverValues($opportunity['AccountId']) as $field => $value) {
                                    $set($field, $value);
                                }
                            }
                            $set('value', isset($data['Amount']) ? number_format((float) $data['Amount'], 2, '.', '') : null);
                        }),
                ])
                    ->key('salesforcePopulateActions')
                    ->alignStart()
                    ->columnSpanFull()
                    ->visible(fn (Get $get, ?Project $record): bool => $record === null && $get('salesforce_project') === true && filled($get('salesforce_id'))),

                TextInput::make('reference_number')
                    ->label('Reference Number')
                    ->placeholder('e.g. LQ-2026-001')
                    ->helperText('Use letters, numbers, hyphens and underscores only.')
                    ->live()
                    ->required()
                    ->rules(['alpha_dash:ascii'])
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    ->validationMessages([
                        'alpha_dash' => 'The reference number may only contain letters, numbers, hyphens and underscores.',
                        'unique' => 'A project with this reference number already exists.',
                    ])
                    ->hidden(fn (Get $get, ?Project $record): bool => $get('salesforce_project') === true
                        && $record === null
                        && blank($get('salesforce_id')))
                    ->dehydratedWhenHidden()
                    ->readOnly(fn (Get $get, ?Project $record): bool => $get('salesforce_project') === true || self::projectDetailsAreReadOnly($record, $forceReadOnly)),

                TextInput::make('customer_name')
                    ->label('Customer Name')
                    ->placeholder('Customer')
                    ->live()
                    ->required()
                    ->maxLength(255)
                    ->readOnly(fn (Get $get, ?Project $record): bool => $get('salesforce_project') === true || self::projectDetailsAreReadOnly($record, $forceReadOnly)),

                TextInput::make('site_location')
                    ->label('Site Location')
                    ->placeholder('Location')
                    ->maxLength(200)
                    ->readOnly(fn (?Project $record): bool => self::projectDetailsAreReadOnly($record, $forceReadOnly)),

                TextInput::make('owner_email')
                    ->label('Project Owner (email)')
                    ->placeholder('owner@company.com')
                    ->email()
                    ->maxLength(255)
                    ->readOnly(fn (Get $get, ?Project $record): bool => $get('salesforce_project') === true || self::projectDetailsAreReadOnly($record, $forceReadOnly)),

                TextInput::make('created_by_email')
                    ->label('Created By (email)')
                    ->placeholder('creator@company.com')
                    ->email()
                    ->maxLength(255)
                    ->default(fn (): ?string => auth()->user()?->email)
                    ->readOnly(fn (?Project $record): bool => ! (auth()->user()?->can('projects.update-creator-email') ?? false)
                        || self::projectDetailsAreReadOnly($record, $forceReadOnly))
                    ->hintAction(
                        Action::make('reassignProjectOwner')
                            ->label('Reassign')
                            ->link()
                            ->color('gray')
                            ->authorize(fn (?Project $record): bool => self::canReassignProject($record, auth()->user()))
                            ->visible(fn (?Project $record): bool => self::canReassignProject($record, auth()->user()))
                            ->modalHeading('Reassign project')
                            ->modalDescription('Select the LuxQuote user who should become the project creator. This does not update Salesforce.')
                            ->modalSubmitActionLabel('OK')
                            ->schema([
                                CheckboxList::make('new_owner_ids')
                                    ->label('User')
                                    ->options(fn (?Project $record): array => self::canReassignProject($record, auth()->user())
                                        ? self::reassignmentUserOptions()
                                        : [])
                                    ->disableOptionWhen(fn (string $value): bool => (int) $value === (int) auth()->id())
                                    ->required()
                                    ->minItems(1)
                                    ->maxItems(1)
                                    ->columns(1)
                                    ->searchable()
                                    ->bulkToggleable(false)
                                    ->validationMessages([
                                        'required' => 'Select one user.',
                                        'min' => 'Select one user.',
                                        'max' => 'Select only one user.',
                                    ]),
                            ])
                            ->action(function (Action $action, array $data, ?Project $record, Set $set): void {
                                $actor = auth()->user();

                                abort_unless(self::canReassignProject($record, $actor), 403);

                                $selectedUserIds = array_values($data['new_owner_ids'] ?? []);

                                if (count($selectedUserIds) !== 1) {
                                    throw ValidationException::withMessages([
                                        'new_owner_ids' => 'Select one user.',
                                    ]);
                                }

                                $newOwner = app(ProjectOwnershipService::class)->reassign(
                                    $record,
                                    $actor,
                                    (int) $selectedUserIds[0],
                                );

                                $record->refresh();
                                $set('created_by_email', $newOwner->email);

                                Notification::make()
                                    ->success()
                                    ->title('Project reassigned')
                                    ->body("{$newOwner->name} is now the LuxQuote project owner.")
                                    ->send();

                                if (! $record->isVisibleTo($actor)) {
                                    $action->successRedirectUrl(ProjectResource::getUrl('index'));
                                }
                            }),
                    ),

                DatePicker::make('date')
                    ->label('Date')
                    ->default(now())
                    ->readOnly(fn (?Project $record): bool => ! (auth()->user()?->can('projects.update-date') ?? false)
                        || self::projectDetailsAreReadOnly($record, $forceReadOnly)),

                Select::make('business_unit')
                    ->label('Business Unit')
                    ->options(fn (): array => array_intersect_key(BusinessUnit::options(), array_flip(auth()->user()?->business_units ?? [])))
                    ->required(fn (?Project $record): bool => $record === null)
                    ->disabled(fn (?Project $record): bool => $record !== null)
                    ->dehydrated(fn (?Project $record): bool => $record === null),

                Hidden::make('visibility')
                    ->default(ProjectVisibility::Open->value),

                Hidden::make('team_id'),

                Select::make('visibility_target')
                    ->label('Project Visibility')
                    ->options(fn (?Project $record): array => self::visibilityTargetOptions($record))
                    ->default(fn (?Project $record): string => self::visibilityTargetForRecord($record))
                    ->afterStateHydrated(function (Select $component, ?Project $record): void {
                        $component->state(self::visibilityTargetForRecord($record));
                    })
                    ->live()
                    ->afterStateUpdated(function (?string $state, Set $set): void {
                        self::applyVisibilityTarget($state, $set);
                    })
                    ->helperText(fn (Get $get): string => self::visibilityTargetHint((string) $get('visibility_target')))
                    ->searchable()
                    ->dehydrated(false)
                    ->required()
                    ->disabled(fn (?Project $record): bool => self::projectDetailsAreReadOnly($record, $forceReadOnly)),

                ToggleButtons::make('currency')
                    ->label('Currency')
                    ->options([
                        'GBP' => '£ GBP',
                        'EUR' => '€ Euro',
                    ])
                    ->default('GBP')
                    ->live()
                    ->grouped()
                    ->visible(fn (): bool => auth()->user()?->can('pricing.view') ?? false)
                    ->disabled(fn (?Project $record): bool => self::projectDetailsAreReadOnly($record, $forceReadOnly))
                    ->columnSpanFull(),

                TextInput::make('value')
                    ->label('Value')
                    ->placeholder('0.00')
                    ->inputMode('decimal')
                    ->rule('numeric')
                    ->formatStateUsing(fn (mixed $state): ?string => filled($state)
                        ? number_format((float) str_replace(',', '', (string) $state), 2, '.', ',')
                        : null)
                    ->mask(RawJs::make('$money($input)'))
                    ->mutateStateForValidationUsing(fn (mixed $state): mixed => is_string($state) ? str_replace(',', '', $state) : $state)
                    ->dehydrateStateUsing(fn (mixed $state): mixed => is_string($state) ? str_replace(',', '', $state) : $state)
                    ->extraAlpineAttributes([
                        'x-on:blur' => <<<'JS'
                            if ($el.value !== '') {
                                $el.value = Number($el.value.replaceAll(',', '')).toLocaleString('en-GB', {
                                    minimumFractionDigits: 2,
                                    maximumFractionDigits: 2,
                                });
                                $el.dispatchEvent(new Event('input', { bubbles: true }));
                            }
                            JS,
                    ])
                    ->minValue(0)
                    ->maxValue(self::MaxProjectValue)
                    ->visible(fn (): bool => auth()->user()?->can('pricing.view') ?? false)
                    ->prefix(fn (Get $get, ?Project $record): string => $get('currency') === 'EUR' ? '€' : '£')
                    ->readOnly(fn (Get $get, ?Project $record): bool => $get('salesforce_project') === true || self::projectDetailsAreReadOnly($record, $forceReadOnly)),

                TextInput::make('branch_name')
                    ->label('Branch Name')
                    ->placeholder('e.g. Birmingham Central')
                    ->maxLength(255)
                    ->afterStateHydrated(function (TextInput $component, ?Project $record): void {
                        if ($record === null || filled($component->getState()) || blank($record->salesforce_id)) {
                            return;
                        }

                        try {
                            $branchName = app(SalesforceService::class)->getOpportunityBranch((string) $record->salesforce_id);

                            if (filled($branchName)) {
                                $component->state(mb_substr($branchName, 0, 255));
                            }
                        } catch (Throwable $exception) {
                            Log::warning('Salesforce branch lookup failed during project details loading', [
                                'project_id' => $record->id,
                                'salesforce_id' => $record->salesforce_id,
                                'exception' => $exception::class,
                            ]);
                        }
                    })
                    ->readOnly(fn (Get $get, ?Project $record): bool => $get('salesforce_project') === true || self::projectDetailsAreReadOnly($record, $forceReadOnly)),

                Toggle::make('has_cover')
                    ->label('Has Cover')
                    ->default(false)
                    ->live()
                    ->afterStateUpdated(function (bool $state, Get $get, Set $set): void {
                        if (! $state) {
                            $set('cover_direction', 'added');
                            $set('cover_1', null);
                            $set('cover_2', null);
                            $set('cover_3', null);

                            return;
                        }

                        foreach (self::defaultCoverValues() as $field => $default) {
                            if (blank($get($field))) {
                                $set($field, $default);
                            }
                        }

                        $set('cover_direction', 'added');
                    })
                    ->visible(fn (): bool => auth()->user()?->can('pricing.view') ?? false)
                    ->disabled(fn (?Project $record): bool => ! (auth()->user()?->can('cover.update') ?? false) || self::projectDetailsAreReadOnly($record, $forceReadOnly)),

                ToggleButtons::make('cover_direction')
                    ->label('Cover Direction')
                    ->hiddenLabel()
                    ->options([
                        'added' => 'Cover is Added',
                        'deducted' => 'Cover is Deducted',
                    ])
                    ->default('added')
                    ->grouped()
                    ->visible(fn (Get $get): bool => (auth()->user()?->can('pricing.view') ?? false) && (bool) $get('has_cover'))
                    ->disabled(fn (?Project $record): bool => ! (auth()->user()?->can('cover.update') ?? false) || self::projectDetailsAreReadOnly($record, $forceReadOnly)),

                Grid::make(3)
                    ->schema([
                        self::coverInput('cover_1', 'Cover 1'),
                        self::coverInput('cover_2', 'Cover 2'),
                        self::coverInput('cover_3', 'Cover 3', '0'),
                    ])
                    ->visible(fn (Get $get): bool => (auth()->user()?->can('pricing.view') ?? false) && (bool) $get('has_cover'))
                    ->columnSpanFull(),

                Textarea::make('quote_notes')
                    ->label('Quote Notes (shown on quote document)')
                    ->placeholder('Notes visible on the quote PDF...')
                    ->rows(3)
                    ->readOnly(fn (?Project $record): bool => self::projectDetailsAreReadOnly($record, $forceReadOnly))
                    ->columnSpanFull(),

                Textarea::make('internal_notes')
                    ->label('Internal Notes (not shown on documents)')
                    ->placeholder('Internal team notes...')
                    ->rows(3)
                    ->readOnly(fn (?Project $record): bool => self::projectDetailsAreReadOnly($record, $forceReadOnly))
                    ->columnSpanFull(),

                Textarea::make('general_notes')
                    ->label('General Notes')
                    ->placeholder('Project notes...')
                    ->rows(3)
                    ->readOnly(fn (?Project $record): bool => self::projectDetailsAreReadOnly($record, $forceReadOnly))
                    ->columnSpanFull(),
            ]);
    }

    public static function projectDetailsAreReadOnly(?Project $record, bool $forceReadOnly = false): bool
    {
        if ($forceReadOnly) {
            return true;
        }

        if ($record === null) {
            return false;
        }

        $activeRevision = $record->activeRevision ?? $record->activeRevision()->first();

        return $activeRevision?->status === ProjectRevisionStatus::Approved;
    }

    public static function canReassignProject(?Project $project, ?User $user): bool
    {
        return $project !== null
            && $user !== null
            && (int) $project->user_id === (int) $user->getKey();
    }

    /**
     * @return array<int, string>
     */
    public static function reassignmentUserOptions(): array
    {
        return User::query()
            ->orderBy('name')
            ->orderBy('id')
            ->pluck('name', 'id')
            ->all();
    }

    public static function salesforceProjectName(?string $name): string
    {
        return app(ProjectNameFormatter::class)->fromSalesforce($name);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    public static function salesforceSelectedReferenceLabel(array $record): string
    {
        return (string) ($record['Project_Reference_Number__c'] ?? '');
    }

    /**
     * @param  array<string, mixed>|null  $state
     * @param  array<string, mixed>|null  $fallbackState
     */
    public static function createActionIsDisabled(?array $state, ?array $fallbackState = null): bool
    {
        $requiredFields = ['name', 'customer_name', 'reference_number'];

        foreach ($requiredFields as $field) {
            if (blank($state[$field] ?? null) && blank($fallbackState[$field] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normaliseVisibilityData(array $data, ?Project $record = null): array
    {
        $data = self::normaliseCoverData($data, $record);
        $data = self::normaliseProjectValueData($data, $record);
        if (! (auth()->user()?->can('projects.update-creator-email') ?? false) || ! array_key_exists('created_by_email', $data)) {
            $data['created_by_email'] = $record?->created_by_email ?? auth()->user()?->email;
        }

        if (! (auth()->user()?->can('projects.update-date') ?? false) || ! array_key_exists('date', $data)) {
            $data['date'] = $record?->date?->format('Y-m-d') ?? now()->toDateString();
        }

        $visibility = $data['visibility'] ?? ProjectVisibility::Open->value;
        $teamId = $data['team_id'] ?? null;

        if ($visibility instanceof ProjectVisibility) {
            $visibility = $visibility->value;
        }

        if ($visibility !== ProjectVisibility::Team->value) {
            $data['visibility'] = $visibility;
            $data['team_id'] = null;

            return $data;
        }

        $allowedTeamIds = auth()->user()?->teams()->pluck('teams.id')->all() ?? [];

        if ($record?->team_id !== null) {
            $allowedTeamIds[] = $record->team_id;
        }

        if (blank($teamId) || ! in_array((int) $teamId, array_map('intval', $allowedTeamIds), true)) {
            $data['visibility'] = ProjectVisibility::Private->value;
            $data['team_id'] = null;

            return $data;
        }

        $data['visibility'] = ProjectVisibility::Team->value;
        $data['team_id'] = (int) $teamId;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function normaliseProjectValueData(array $data, ?Project $record): array
    {
        if (! array_key_exists('value', $data)) {
            if ($record !== null) {
                $data['value'] = $record->value;
            }

            return $data;
        }

        if ($data['value'] === '' || $data['value'] === null) {
            $data['value'] = null;

            return $data;
        }

        $data['value'] = number_format(min(self::MaxProjectValue, max(0, (float) $data['value'])), 2, '.', '');

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function normaliseCoverData(array $data, ?Project $record): array
    {
        if ((auth()->user()?->can('pricing.view') ?? false) && (auth()->user()?->can('cover.update') ?? false)) {
            if (! array_key_exists('has_cover', $data)) {
                if ($record === null) {
                    unset($data['has_cover']);
                    unset($data['cover_direction']);

                    foreach (['cover_1', 'cover_2', 'cover_3'] as $field) {
                        unset($data[$field]);
                    }

                    return $data;
                }

                $data['has_cover'] = $record->has_cover;
                $data['cover_direction'] = $record->cover_direction;

                foreach (['cover_1', 'cover_2', 'cover_3'] as $field) {
                    $data[$field] = $record->{$field};
                }

                return $data;
            }

            $data['has_cover'] = (bool) ($data['has_cover'] ?? false);

            if (! $data['has_cover']) {
                $data['cover_direction'] = 'added';
                $data['cover_1'] = null;
                $data['cover_2'] = null;
                $data['cover_3'] = null;

                return $data;
            }

            foreach (self::defaultCoverValues() as $field => $default) {
                if (($data[$field] ?? null) === '' || ($data[$field] ?? null) === null) {
                    $data[$field] = $default;

                    continue;
                }

                $data[$field] = number_format(min(999.99, max(0, (float) $data[$field])), 2, '.', '');
            }

            if (! in_array($data['cover_direction'] ?? null, ['added', 'deducted'], true)) {
                $data['cover_direction'] = 'added';
            }

            return $data;
        }

        foreach (['cover_1', 'cover_2', 'cover_3'] as $field) {
            if ($record === null) {
                unset($data[$field]);

                continue;
            }

            $data[$field] = $record->{$field};
        }

        if ($record === null) {
            unset($data['has_cover']);
            unset($data['cover_direction']);
        } else {
            $data['has_cover'] = $record->has_cover;
            $data['cover_direction'] = $record->cover_direction;
        }

        return $data;
    }

    /**
     * @return array<string, string>
     */
    private static function defaultCoverValues(): array
    {
        return [
            'cover_1' => '5.00',
            'cover_2' => '5.00',
            'cover_3' => '0.00',
        ];
    }

    private static function coverInput(string $field, string $label, string $placeholder = '5'): TextInput
    {
        return TextInput::make($field)
            ->label($label)
            ->placeholder($placeholder)
            ->numeric()
            ->inputMode('numeric')
            ->rule('multiple_of:1')
            ->formatStateUsing(fn (mixed $state): mixed => is_numeric($state) && (float) $state == (int) $state ? (string) (int) $state : $state)
            ->suffix('%')
            ->minValue(0)
            ->maxValue(999.99)
            ->extraInputAttributes(['step' => '1', 'data-cover-input' => true, 'x-on:wheel.prevent' => ''])
            ->readOnly(fn (?Project $record): bool => ! (auth()->user()?->can('cover.update') ?? false) || self::projectDetailsAreReadOnly($record));
    }

    /**
     * @return array<string, string>
     */
    private static function visibilityTargetOptions(?Project $record): array
    {
        $options = [
            ProjectVisibility::Open->value => 'Open',
            ProjectVisibility::Private->value => 'Private',
        ];

        $teams = auth()->user()?->teams()
            ->orderBy('name')
            ->pluck('name', 'teams.id')
            ->all() ?? [];

        if ($record?->team_id !== null && ! array_key_exists($record->team_id, $teams)) {
            $record->loadMissing('team');

            if ($record->team !== null) {
                $teams[$record->team_id] = $record->team->name;
            }
        }

        foreach ($teams as $id => $name) {
            $options["team:{$id}"] = "Team: {$name}";
        }

        return $options;
    }

    private static function visibilityTargetForRecord(?Project $record): string
    {
        if ($record?->visibility === ProjectVisibility::Team && $record->team_id !== null) {
            return "team:{$record->team_id}";
        }

        return $record?->visibility?->value ?? ProjectVisibility::Open->value;
    }

    private static function applyVisibilityTarget(?string $state, Set $set): void
    {
        if (str_starts_with((string) $state, 'team:')) {
            $set('visibility', ProjectVisibility::Team->value);
            $set('team_id', (int) str_replace('team:', '', (string) $state));

            return;
        }

        $set('visibility', $state === ProjectVisibility::Private->value
            ? ProjectVisibility::Private->value
            : ProjectVisibility::Open->value);
        $set('team_id', null);
    }

    private static function visibilityTargetHint(string $target): string
    {
        if ($target === ProjectVisibility::Private->value) {
            return 'Only you can see this project.';
        }

        if (str_starts_with($target, 'team:')) {
            return 'Only you and members of the selected team can see this project.';
        }

        return 'All logged-in users can see this project.';
    }

    private static function selectSalesforceOpportunity(?string $salesforceId, Set $set): void
    {
        if (blank($salesforceId)) {
            self::clearSalesforceSelection($set);

            return;
        }

        self::clearUnconfirmedSalesforceDetails($set);

        $record = app(SalesforceService::class)->getOpportunityById($salesforceId);

        if ($record === null) {
            Notification::make()
                ->warning()
                ->title('Salesforce project details were not loaded')
                ->body('The project appeared in search, but its details could not be fetched. Check Salesforce field permissions for the integration user.')
                ->send();

            return;
        }

        $set('name', self::salesforceProjectName($record['Name'] ?? ''));
        $set('reference_number', $record['Project_Reference_Number__c'] ?? null);
        $set('salesforce_id', $record['Id'] ?? null);
        $set('salesforce_reference_id', $record['Id'] ?? null);
        $set('salesforce_pending_data', json_encode($record));
        $set('branch_name', data_get($record, 'CEF_Branch__r.Name'));
        $set('business_unit', $record['Business_Unit__c'] ?? null);
    }

    private static function clearSalesforceSelection(Set $set): void
    {
        self::clearUnconfirmedSalesforceDetails($set);

        $set('name', null);
        $set('reference_number', null);
        $set('salesforce_id', null);
        $set('salesforce_reference_id', null);
        $set('salesforce_pending_data', null);
    }

    private static function clearUnconfirmedSalesforceDetails(Set $set): void
    {
        foreach ([
            'customer_name',
            'site_location',
            'owner_email',
            'branch_name',
            'cover_percentage',
            'cover_1',
            'cover_2',
            'cover_3',
            'value',
            'quote_notes',
            'internal_notes',
            'general_notes',
        ] as $field) {
            $set($field, null);
        }

        $set('created_by_email', auth()->user()?->email);
        $set('date', now()->toDateString());
    }
}
