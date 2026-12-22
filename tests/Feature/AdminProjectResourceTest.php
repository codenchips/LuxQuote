<?php

namespace Tests\Feature;

use App\Enums\ProjectLineType;
use App\Enums\ProjectRevisionStatus;
use App\Enums\ProjectStatus;
use App\Enums\ProjectVisibility;
use App\Filament\Resources\ActivityLogs\Pages\ListActivityLogs;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Filament\Resources\Projects\Pages\OutputProject;
use App\Filament\Resources\Projects\Pages\ProjectHistory;
use App\Filament\Resources\Projects\Pages\ValidationProject;
use App\Filament\Resources\Projects\Pages\ViewProject;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Resources\Projects\Schemas\ProjectForm;
use App\Models\ActivityLog;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Project;
use App\Models\ProjectArea;
use App\Models\ProjectLine;
use App\Models\ProjectRevision;
use App\Models\ProjectTender;
use App\Models\Team;
use App\Models\User;
use App\Services\ProjectOwnershipService;
use App\Services\ProjectSchedulePdfService;
use App\Services\SalesforceProjectRefreshService;
use App\Services\SalesforceService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdminProjectResourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_urls_use_the_reference_number(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Route Key Project',
            'reference_number' => '20930',
        ]);

        $this->assertSame('20930', $project->getRouteKey());
        $this->assertSame('/projects/20930', ProjectResource::getUrl('view', ['record' => $project], false));
        $this->assertStringStartsWith(
            '/projects/20930/pdf/schedule',
            route('projects.pdf.schedule', [
                'project' => $project,
                'revision' => $project->active_revision_id,
            ], false),
        );

        $this->get(ProjectResource::getUrl('view', ['record' => $project], false))
            ->assertOk()
            ->assertSee('Route Key Project');
    }

    public function test_legacy_project_id_urls_still_resolve(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Legacy Route Project',
            'reference_number' => 'LEGACY-20930',
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->assertSee('Legacy Route Project');

        $this->get('/projects/'.$project->id)
            ->assertOk()
            ->assertSee('Legacy Route Project');
    }

    public function test_project_revisions_progress_from_p1_to_p2_and_p3(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();

        $this->assertSame(1, $project->revision);
        $this->assertSame('P1', $project->activeRevision->label());

        $component = Livewire::test(ViewProject::class, ['record' => $project->id])
            ->assertSee('P1')
            ->set('revisionsModalOpen', true)
            ->assertSee('Create New Revision')
            ->call('createNewRevision');

        $this->assertSame(2, $project->fresh()->revision);
        $this->assertSame('P2', $project->fresh()->activeRevision->label());

        $component
            ->set('revisionsModalOpen', true)
            ->assertSee('P2')
            ->call('createNewRevision');

        $this->assertSame(3, $project->fresh()->revision);
        $this->assertSame('P3', $project->fresh()->activeRevision->label());
        $this->assertSame([1, 2, 3], $project->revisions()->pluck('revision_number')->all());
    }

    public function test_creating_new_revision_resets_design_complete_status_to_in_progress(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'status' => ProjectStatus::DesignComplete,
        ]);
        $sourceRevisionId = $project->active_revision_id;

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('createNewRevision');

        $project->refresh();

        $this->assertNotSame($sourceRevisionId, $project->active_revision_id);
        $this->assertSame(2, $project->revision);
        $this->assertSame(ProjectStatus::InProgress, $project->status);
        $this->assertSame(ProjectRevisionStatus::Draft, $project->activeRevision->status);
    }

    public function test_project_view_uses_the_project_currency_symbol(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'currency' => 'EUR',
            'value' => 1234.56,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->assertSee('€');
    }

    public function test_project_create_form_requires_key_project_fields(): void
    {
        $this->assertTrue(ProjectForm::createActionIsDisabled([
            'name' => 'Office Fit Out',
            'customer_name' => 'Example Customer',
            'reference_number' => '',
        ]));

        $this->assertFalse(ProjectForm::createActionIsDisabled([
            'name' => 'Office Fit Out',
            'customer_name' => 'Example Customer',
            'reference_number' => 'LQ-001',
        ]));

        $this->assertFalse(ProjectForm::createActionIsDisabled(
            [
                'name' => null,
                'customer_name' => null,
                'reference_number' => null,
            ],
            [
                'name' => 'Office Fit Out',
                'customer_name' => 'Example Customer',
                'reference_number' => 'LQ-001',
            ],
        ));
    }

    public function test_project_create_modal_submit_enables_when_required_fields_are_populated(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $component = Livewire::test(ListProjects::class)
            ->mountAction('create');

        $this->assertTrue(ProjectForm::createActionIsDisabled($component->instance()->mountedActions[0]['data'] ?? null));

        $component
            ->setActionData([
                'name' => 'Office Fit Out',
                'customer_name' => 'Example Customer',
                'reference_number' => 'LQ-001',
            ]);

        $this->assertFalse(ProjectForm::createActionIsDisabled($component->instance()->mountedActions[0]['data'] ?? null));
        $this->assertTrue($component->instance()->getMountedAction()->getModalSubmitAction()->isEnabled());
    }

    public function test_salesforce_project_names_are_preserved_exactly(): void
    {
        $mixedCaseName = "  McDONALD's – ÉCOLE / Phase ii  ";
        $this->assertSame($mixedCaseName, ProjectForm::salesforceProjectName($mixedCaseName));

        $this->assertSame(
            'HARTWEST PRIMARY SCHOOL',
            ProjectForm::salesforceProjectName('HARTWEST PRIMARY SCHOOL'),
        );

        $this->assertSame(
            'NHS EASTPOINT CENTRE',
            ProjectForm::salesforceProjectName('NHS EASTPOINT CENTRE'),
        );

        $this->assertSame(
            'UK HOSPITAL LV ROOM',
            ProjectForm::salesforceProjectName('UK HOSPITAL LV ROOM'),
        );
    }

    public function test_selected_salesforce_reference_label_only_contains_the_reference_number(): void
    {
        $this->assertSame(
            '22600',
            ProjectForm::salesforceSelectedReferenceLabel([
                'Project_Reference_Number__c' => '22600',
                'Name' => 'Hartwest Primary School',
            ]),
        );
    }

    public function test_selecting_a_salesforce_reference_selects_the_matching_project(): void
    {
        $this->travelTo('2026-06-23');

        config(['services.salesforce.url' => 'https://example.my.salesforce.com']);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/services/oauth2/token')) {
                return Http::response([
                    'access_token' => 'test-token',
                    'instance_url' => 'https://example.my.salesforce.com',
                ]);
            }

            if (str_contains($request->url(), '/services/data/v65.0/query/')) {
                return Http::response([
                    'records' => [[
                        'Id' => '006000000000001AAA',
                        'Name' => 'HARTEST PRIMARY SCHOOL',
                        'Project_Reference_Number__c' => '22600',
                        'CEF_Branch__c' => '001000000000001AAA',
                        'CEF_Branch__r' => ['Name' => 'Birmingham Central'],
                        'Account' => ['Name' => 'Example Customer'],
                        'Owner' => ['Email' => 'owner@example.com'],
                    ]],
                ]);
            }

            return Http::response([], 500);
        });

        $component = Livewire::test(ListProjects::class)
            ->mountAction('create')
            ->setActionData([
                'customer_name' => 'Previous Customer',
                'site_location' => 'Previous Location',
                'owner_email' => 'previous-owner@example.com',
                'created_by_email' => 'wrong-creator@example.com',
                'date' => '2025-01-01',
                'branch_name' => 'Previous Branch',
                'cover_percentage' => '12.5',
                'value' => 1000,
                'quote_notes' => 'Previous quote notes',
                'internal_notes' => 'Previous internal notes',
                'general_notes' => 'Previous general notes',
            ])
            ->set('mountedActions.0.data.salesforce_reference_id', '006000000000001AAA');

        $data = $component->instance()->mountedActions[0]['data'];

        $this->assertSame('006000000000001AAA', $data['salesforce_id']);
        $this->assertSame('006000000000001AAA', $data['salesforce_reference_id']);
        $this->assertSame('HARTEST PRIMARY SCHOOL', $data['name']);
        $this->assertSame('22600', $data['reference_number']);
        $this->assertStringContainsString('HARTEST PRIMARY SCHOOL', $data['salesforce_pending_data']);
        $this->assertNull($data['customer_name']);
        $this->assertNull($data['site_location']);
        $this->assertNull($data['owner_email']);
        $this->assertSame($admin->email, $data['created_by_email']);
        $this->assertSame('2026-06-23', $data['date']);
        $this->assertSame('Birmingham Central', $data['branch_name']);
        $this->assertNull($data['cover_percentage']);
        $this->assertNull($data['value']);
        $this->assertNull($data['quote_notes']);
        $this->assertNull($data['internal_notes']);
        $this->assertNull($data['general_notes']);
    }

    public function test_project_create_rejects_unsafe_references(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        foreach (['ab/de', 'ab\\de', 'ab de', 'ab?de', 'ab#de', 'ab%2Fde', 'café', '.', '..'] as $reference) {
            Livewire::test(ListProjects::class)
                ->callAction('create', [
                    'salesforce_project' => false,
                    'name' => 'Unsafe Reference Project',
                    'customer_name' => 'Example Customer',
                    'reference_number' => $reference,
                ])
                ->assertHasActionErrors(['reference_number' => ['alpha_dash', 'The reference number may only contain letters, numbers, hyphens and underscores.']])
                ->assertNotified('Project could not be created');
        }

        $this->assertDatabaseCount('projects', 0);
    }

    public function test_project_create_accepts_a_url_safe_reference(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(ListProjects::class)
            ->callAction('create', [
                'salesforce_project' => false,
                'name' => 'Safe Reference Project',
                'customer_name' => 'Example Customer',
                'reference_number' => 'LQ-2026_abc123',
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('projects', ['reference_number' => 'LQ-2026_abc123']);
    }

    public function test_project_create_shows_errors_for_missing_required_fields(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $component = Livewire::test(ListProjects::class)->mountAction('create');

        $submitAction = $component->instance()->getMountedAction()->getModalSubmitAction();
        $this->assertTrue($submitAction->isEnabled());
        $this->assertArrayNotHasKey('x-bind:disabled', $submitAction->getExtraAttributes());

        $component->setActionData(['salesforce_project' => false])->callMountedAction()
            ->assertHasActionErrors([
                'name' => 'required',
                'customer_name' => 'required',
                'reference_number' => 'required',
            ])
            ->assertNotified('Project could not be created');

        $this->assertDatabaseCount('projects', 0);
    }

    public function test_project_edit_rejects_unsafe_references(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $project = Project::factory()->for($admin)->create(['reference_number' => 'SAFE-REF']);

        Livewire::test(ViewProject::class, ['record' => $project->getRouteKey()])
            ->callAction('editProject', ['reference_number' => 'ab/de'])
            ->assertHasActionErrors(['reference_number' => ['alpha_dash', 'The reference number may only contain letters, numbers, hyphens and underscores.']]);

        Livewire::test(ListProjects::class)
            ->callTableAction('editProject', $project, ['reference_number' => 'ab/de'])
            ->assertHasTableActionErrors(['reference_number' => 'alpha_dash']);

        $this->assertSame('SAFE-REF', $project->fresh()->reference_number);
    }

    public function test_salesforce_project_refresh_rejects_unsafe_references(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create([
            'name' => 'Original Project',
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
            'reference_number' => 'SAFE-REF',
        ]);

        $this->mock(SalesforceService::class)
            ->shouldReceive('getOpportunityById')
            ->once()
            ->with($project->salesforce_id)
            ->andReturn([
                'Name' => 'Changed Project',
                'Project_Reference_Number__c' => 'ab/de',
            ]);

        $service = app(SalesforceProjectRefreshService::class);
        $preview = $service->preview($project);
        $result = $preview['success']
            ? $service->refresh($project, $preview['token'], array_keys($preview['attributes']))
            : $preview;

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('may only contain letters, numbers, hyphens and underscores', $result['message']);
        $this->assertSame('SAFE-REF', $project->fresh()->reference_number);
        $this->assertSame('Original Project', $project->fresh()->name);
    }

    public function test_duplicate_project_create_shows_a_validation_notification(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        Project::factory()->for($admin)->create([
            'name' => 'Existing Salesforce Project',
            'reference_number' => '25948',
        ]);

        Livewire::test(ListProjects::class)
            ->mountAction('create')
            ->setActionData([
                'salesforce_project' => true,
                'salesforce_id' => '006000000000001AAA',
                'salesforce_reference_id' => '006000000000001AAA',
                'salesforce_pending_data' => json_encode([
                    'Id' => '006000000000001AAA',
                    'Name' => 'Existing Salesforce Project',
                    'Project_Reference_Number__c' => '25948',
                ]),
                'name' => 'Existing Salesforce Project',
                'reference_number' => '25948',
                'customer_name' => 'Example Customer',
                'created_by_email' => $admin->email,
                'date' => now()->toDateString(),
            ])
            ->callMountedAction()
            ->assertHasActionErrors(['reference_number'])
            ->assertNotified('Project already exists');

        $this->assertSame(1, Project::query()->where('reference_number', '25948')->count());
    }

    public function test_existing_salesforce_project_details_show_and_save_a_missing_branch_from_the_pdf_lookup(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $project = Project::factory()->for($admin)->create([
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
            'branch_name' => null,
        ]);

        $service = $this->mock(SalesforceService::class);
        $service->shouldReceive('getOpportunityBranch')->atLeast()->once()->with($project->salesforce_id)->andReturn('CEF Glasgow City Centre');
        $service->shouldReceive('getOpportunityOwner')->andReturn(null);

        $component = Livewire::test(ViewProject::class, ['record' => $project->id])
            ->mountAction('editProject')
            ->assertActionDataSet(['branch_name' => 'CEF Glasgow City Centre']);

        $this->assertNull($project->fresh()->branch_name);
        $component->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('CEF Glasgow City Centre', $project->fresh()->branch_name);
    }

    public function test_saved_branch_is_preserved_when_opening_project_details(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create([
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
            'branch_name' => 'Stored Branch',
        ]);
        $service = $this->mock(SalesforceService::class);
        $service->shouldNotReceive('getOpportunityBranch');
        $service->shouldReceive('getOpportunityOwner')->andReturn(null);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->mountAction('editProject')
            ->assertActionDataSet(['branch_name' => 'Stored Branch']);
    }

    public function test_failed_branch_lookup_does_not_prevent_project_details_from_opening(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create([
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
            'branch_name' => null,
        ]);
        $service = $this->mock(SalesforceService::class);
        $service->shouldReceive('getOpportunityBranch')->andThrow(new \RuntimeException('Salesforce unavailable'));
        $service->shouldReceive('getOpportunityOwner')->andReturn(null);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->mountAction('editProject')
            ->assertActionDataSet(['branch_name' => null]);
        $this->assertNull($project->fresh()->branch_name);
    }

    public function test_salesforce_branch_refresh_only_replaces_the_branch_when_selected(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create([
            'name' => 'Original Name',
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
            'branch_name' => 'Original Branch',
        ]);
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->twice()->andReturn([
            'Name' => 'Fetched Name',
            'CEF_Branch__r' => ['Name' => 'CEF Glasgow City Centre'],
        ]);
        $service = app(SalesforceProjectRefreshService::class);
        $preview = $service->preview($project);
        $this->assertSame('Branch Name', $service->fieldLabels($project, $preview['token'])['branch_name']);
        $this->assertTrue($service->refresh($project, $preview['token'], [])['success']);
        $this->assertSame('Original Branch', $project->fresh()->branch_name);

        $preview = $service->preview($project);
        $this->assertTrue($service->refresh($project, $preview['token'], ['branch_name'])['success']);
        $this->assertSame('CEF Glasgow City Centre', $project->fresh()->branch_name);
        $this->assertSame('Original Name', $project->fresh()->name);
    }

    public function test_salesforce_project_creation_stores_the_opportunity_branch(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->instance(SalesforceService::class, new class extends SalesforceService
        {
            public function getOpportunityById(string $id): ?array
            {
                return [
                    'Id' => $id,
                    'Name' => 'BRANCH PROJECT',
                    'Project_Reference_Number__c' => 'BRANCH-001',
                    'CEF_Branch__c' => '001000000000001AAA',
                    'CEF_Branch__r' => ['Name' => 'Birmingham Central'],
                ];
            }
        });

        Livewire::test(ListProjects::class)
            ->mountAction('create')
            ->setActionData([
                'salesforce_project' => true,
                'salesforce_id' => '006000000000001AAA',
                'salesforce_reference_id' => '006000000000001AAA',
                'salesforce_pending_data' => json_encode([
                    'Id' => '006000000000001AAA',
                    'Name' => 'BRANCH PROJECT',
                    'Project_Reference_Number__c' => 'BRANCH-001',
                    'CEF_Branch__c' => '001000000000001AAA',
                    'CEF_Branch__r' => ['Name' => 'Birmingham Central'],
                ]),
                'name' => 'Branch Project',
                'reference_number' => 'BRANCH-001',
                'customer_name' => 'Example Customer',
                'created_by_email' => $admin->email,
                'date' => now()->toDateString(),
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas(Project::class, [
            'salesforce_id' => '006000000000001AAA',
            'branch_name' => 'Birmingham Central',
            'name' => 'BRANCH PROJECT',
        ]);
    }

    public function test_salesforce_project_details_can_be_refreshed_without_changing_luxquote_value(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Old Salesforce Project',
            'reference_number' => 'SF-OLD',
            'customer_name' => 'Old Customer',
            'owner_email' => 'old-owner@example.com',
            'owner_name' => 'Old Owner',
            'branch_name' => 'Old Branch',
            'value' => 12345.67,
            'currency' => 'GBP',
            'visibility' => ProjectVisibility::Private,
            'quote_notes' => 'Keep this local note',
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
        ]);

        $this->instance(SalesforceService::class, new class extends SalesforceService
        {
            public function getOpportunityById(string $id): ?array
            {
                return [
                    'Id' => $id,
                    'Name' => 'NEW NHS SALESFORCE PROJECT',
                    'Project_Reference_Number__c' => 'SF-NEW',
                    'Miscellaneous_Customer_Name__c' => 'New Customer',
                    'Owner' => [
                        'Name' => 'New Owner',
                        'Email' => 'new-owner@example.com.invalid',
                    ],
                    'CEF_Branch__r' => ['Name' => 'New Branch'],
                    'CEF_Cover__c' => 7.5,
                    'Amount' => 999999.99,
                ];
            }
        });

        $service = app(SalesforceProjectRefreshService::class);
        $preview = $service->preview($project);
        $result = $preview['success']
            ? $service->refresh($project, $preview['token'], array_values(array_diff(array_keys($preview['attributes']), ['value'])), true)
            : $preview;
        $project->refresh();

        $this->assertSame('999999.99', $preview['attributes']['value']);
        $this->assertTrue($result['success']);
        $this->assertSame('NEW NHS SALESFORCE PROJECT', $project->name);
        $this->assertSame('SF-NEW', $project->reference_number);
        $this->assertSame('New Customer', $project->customer_name);
        $this->assertSame('new-owner@example.com', $project->owner_email);
        $this->assertSame('New Owner', $project->owner_name);
        $this->assertSame('New Branch', $project->branch_name);
        $this->assertTrue($project->has_cover);
        $this->assertSame('7.50', $project->cover_1);
        $this->assertSame('5.00', $project->cover_2);
        $this->assertSame('0.00', $project->cover_3);
        $this->assertSame('12345.67', $project->value);
        $this->assertSame('GBP', $project->currency);
        $this->assertSame(ProjectVisibility::Private, $project->visibility);
        $this->assertSame('Keep this local note', $project->quote_notes);

        $payload = ActivityLog::query()
            ->where('project_id', $project->id)
            ->where('action_type', 'project.updated')
            ->latest('id')
            ->value('payload');

        $this->assertArrayNotHasKey('value', $payload ?? []);
    }

    public function test_failed_salesforce_project_refresh_leaves_luxquote_details_unchanged(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Unchanged Salesforce Project',
            'customer_name' => 'Unchanged Customer',
            'value' => 876.54,
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
        ]);
        $originalAttributes = $project->only(['name', 'customer_name', 'value']);
        $originalUpdatedAt = $project->updated_at?->toISOString();

        $this->instance(SalesforceService::class, new class extends SalesforceService
        {
            public function getOpportunityById(string $id): ?array
            {
                return null;
            }
        });

        $service = app(SalesforceProjectRefreshService::class);
        $preview = $service->preview($project);
        $result = $preview['success']
            ? $service->refresh($project, $preview['token'], array_keys($preview['attributes']))
            : $preview;

        $this->assertFalse($result['success']);
        $this->assertSame($originalAttributes, $project->fresh()->only(array_keys($originalAttributes)));
        $this->assertSame($originalUpdatedAt, $project->fresh()->updated_at?->toISOString());
    }

    public function test_salesforce_refresh_dialog_only_applies_selected_fields_and_preserves_unsaved_fields(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $project = Project::factory()->for($admin)->create([
            'name' => 'Original Project',
            'customer_name' => 'Original Customer',
            'reference_number' => 'ORIGINAL-REF',
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
        ]);

        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->once()->andReturn([
            'Name' => 'EXACT Salesforce NAME',
            'Miscellaneous_Customer_Name__c' => 'Fetched Customer',
            'Project_Reference_Number__c' => 'invalid/reference',
        ]);

        $component = Livewire::test(ViewProject::class, ['record' => $project->id])
            ->mountAction('editProject')
            ->setActionData(['site_location' => 'Unsaved site location'])
            ->mountAction(TestAction::make('refreshSalesforceProject')->schemaComponent('salesforceRefreshActions', 'mountedActionSchema0'))
            ->assertActionMounted(TestAction::make('refreshSalesforceProject')->schemaComponent('salesforceRefreshActions', 'mountedActionSchema0'))
            ->assertActionDataSet(['selected_fields' => []]);

        $this->assertSame('Original Project', $project->fresh()->name);

        $component->setActionData(['selected_fields' => ['name']])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('EXACT Salesforce NAME', $project->fresh()->name);
        $this->assertSame('Original Customer', $project->fresh()->customer_name);
        $this->assertSame('ORIGINAL-REF', $project->fresh()->reference_number);
        $this->assertSame('EXACT Salesforce NAME', $component->instance()->mountedActions[0]['data']['name']);
        $this->assertSame('Unsaved site location', $component->instance()->mountedActions[0]['data']['site_location']);
    }

    public function test_salesforce_refresh_lists_unchanged_import_fields_and_can_apply_amount_only(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create([
            'name' => 'EXACT PROJECT NAME',
            'reference_number' => 'SAME-REF',
            'customer_name' => 'Same Customer',
            'owner_email' => 'original-owner@example.com',
            'owner_name' => 'Original Owner',
            'branch_name' => 'Same Branch',
            'value' => 100,
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
        ]);
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->once()->andReturn([
            'Name' => 'EXACT PROJECT NAME',
            'Project_Reference_Number__c' => 'SAME-REF',
            'Account' => ['Name' => 'Same Customer'],
            'Owner' => ['Name' => 'Fetched Owner', 'Email' => 'fetched-owner@example.com'],
            'CEF_Branch__r' => ['Name' => 'Same Branch'],
            'CEF_Cover__c' => 5,
            'Amount' => 2500.50,
        ]);

        $service = app(SalesforceProjectRefreshService::class);
        $preview = $service->preview($project);
        $labels = $service->fieldLabels($project, $preview['token']);

        foreach (['name', 'reference_number', 'customer_name', 'value', 'owner_name', 'owner_email', 'branch_name', 'has_cover', 'cover_direction', 'cover_1', 'cover_2', 'cover_3'] as $field) {
            $this->assertArrayHasKey($field, $labels);
        }

        $result = $service->refresh($project, $preview['token'], ['value']);

        $this->assertTrue($result['success']);
        $this->assertSame(['value' => '2500.50'], $result['attributes']);
        $this->assertSame('2500.50', $project->fresh()->value);
        $this->assertSame('original-owner@example.com', $project->fresh()->owner_email);
        $this->assertSame('Original Owner', $project->fresh()->owner_name);
        $this->assertFalse($project->fresh()->has_cover);
    }

    public function test_salesforce_refresh_rejects_invalid_selected_amounts(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create([
            'value' => 100,
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
        ]);
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->twice()
            ->andReturn(['Amount' => -1], ['Amount' => 'invalid']);
        $service = app(SalesforceProjectRefreshService::class);

        foreach ([0, 1] as $attempt) {
            $preview = $service->preview($project);
            $this->assertFalse($service->refresh($project, $preview['token'], ['value'])['success']);
            $this->assertSame('100.00', $project->fresh()->value);
        }
    }

    public function test_salesforce_refresh_rejects_unknown_fields_and_tokens(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create([
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
        ]);
        $original = $project->fresh()->getRawOriginal();
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->once()->andReturn(['Name' => 'Fetched Name']);
        $service = app(SalesforceProjectRefreshService::class);
        $preview = $service->preview($project);

        $this->assertFalse($service->refresh($project, $preview['token'], ['value'])['success']);
        $this->assertFalse($service->refresh($project, 'forged-token', ['name'])['success']);
        $otherProject = Project::factory()->create(['salesforce_project' => true, 'salesforce_id' => $project->salesforce_id]);
        $this->assertFalse($service->refresh($otherProject, $preview['token'], ['name'])['success']);

        $this->actingAs(User::factory()->admin()->create());
        $this->assertFalse($service->refresh($project, $preview['token'], ['name'])['success']);
        $this->assertSame($original, $project->fresh()->getRawOriginal());
    }

    public function test_salesforce_refresh_selecting_no_fields_leaves_all_project_values_unchanged(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['salesforce_project' => true, 'salesforce_id' => '006000000000001AAA']);
        $original = $project->fresh()->getRawOriginal();
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->once()->andReturn(['Name' => 'Fetched Name']);
        $service = app(SalesforceProjectRefreshService::class);
        $preview = $service->preview($project);

        $this->assertTrue($service->refresh($project, $preview['token'], [])['success']);
        $this->assertSame($original, $project->fresh()->getRawOriginal());
    }

    public function test_salesforce_refresh_hides_and_rejects_cover_without_pricing_permissions(): void
    {
        $this->actingAs(User::factory()->create());
        $project = Project::factory()->create(['salesforce_project' => true, 'salesforce_id' => '006000000000001AAA']);
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->once()->andReturn([
            'Name' => 'Fetched Name', 'CEF_Cover__c' => 8, 'Amount' => 2500,
        ]);
        $service = app(SalesforceProjectRefreshService::class);
        $preview = $service->preview($project);

        $this->assertArrayNotHasKey('cover_1', $preview['attributes']);
        $this->assertArrayNotHasKey('value', $preview['attributes']);
        $this->assertFalse($service->refresh($project, $preview['token'], ['value'])['success']);
        $this->assertArrayNotHasKey('cover_1', $service->fieldLabels($project, $preview['token']));
        $this->assertFalse($service->refresh($project, $preview['token'], ['cover_1'])['success']);
    }

    public function test_salesforce_refresh_rejects_stale_selected_values(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['salesforce_project' => true, 'salesforce_id' => '006000000000001AAA']);
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->once()->andReturn(['Name' => 'Fetched Name']);
        $service = app(SalesforceProjectRefreshService::class);
        $preview = $service->preview($project);
        $project->update(['name' => 'Changed after preview']);

        $this->assertFalse($service->refresh($project, $preview['token'], ['name'])['success']);
        $this->assertSame('Changed after preview', $project->fresh()->name);
    }

    public function test_salesforce_refresh_requires_project_details_permission_server_side(): void
    {
        $this->actingAs(User::factory()->technical()->create());
        $project = Project::factory()->create(['salesforce_project' => true, 'salesforce_id' => '006000000000001AAA']);

        $this->expectException(HttpException::class);
        app(SalesforceProjectRefreshService::class)->preview($project);
    }

    public function test_salesforce_refresh_rejects_expired_previews(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['salesforce_project' => true, 'salesforce_id' => '006000000000001AAA']);
        $originalName = $project->name;
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->once()->andReturn(['Name' => 'Fetched Name']);
        $service = app(SalesforceProjectRefreshService::class);
        $preview = $service->preview($project);
        $this->travel(16)->minutes();

        $this->assertFalse($service->refresh($project, $preview['token'], ['name'])['success']);
        $this->assertSame($originalName, $project->fresh()->name);
    }

    public function test_salesforce_refresh_cannot_change_an_approved_revision(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['salesforce_project' => true, 'salesforce_id' => '006000000000001AAA']);
        $project->activeRevision->update(['status' => ProjectRevisionStatus::Approved]);

        $this->expectException(HttpException::class);
        app(SalesforceProjectRefreshService::class)->preview($project);
    }

    public function test_current_owner_can_reassign_a_project_without_contacting_salesforce(): void
    {
        $owner = User::factory()->create([
            'name' => 'Current Owner',
            'email' => 'current-owner@example.com',
        ]);
        $newOwner = User::factory()->create([
            'name' => 'New Owner',
            'email' => 'new-owner@example.com',
        ]);
        $project = Project::factory()->for($owner)->create([
            'created_by_email' => $owner->email,
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
        ]);

        $this->actingAs($owner);
        Http::fake();

        $selectedOwner = app(ProjectOwnershipService::class)->reassign($project, $owner, $newOwner->id);

        $project->refresh();

        $this->assertTrue($selectedOwner->is($newOwner));
        $this->assertTrue($project->user->is($newOwner));
        $this->assertSame($newOwner->email, $project->created_by_email);
        Http::assertNothingSent();

        $payload = ActivityLog::query()
            ->where('project_id', $project->id)
            ->where('action_type', 'project.updated')
            ->latest('id')
            ->value('payload');

        $this->assertSame($owner->id, $payload['user_id']['old'] ?? null);
        $this->assertSame($newOwner->id, $payload['user_id']['new'] ?? null);
    }

    public function test_non_owner_cannot_reassign_a_project_even_when_they_are_an_administrator(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $newOwner = User::factory()->create();
        $project = Project::factory()->for($owner)->create([
            'created_by_email' => $owner->email,
        ]);

        $this->actingAs($admin);

        try {
            app(ProjectOwnershipService::class)->reassign($project, $admin, $newOwner->id);
            $this->fail('A non-owner was able to reassign the project.');
        } catch (AuthorizationException $exception) {
            $this->assertSame('Only the current project owner can reassign this project.', $exception->getMessage());
        }

        $this->assertTrue($project->fresh()->user->is($owner));
        $this->assertSame($owner->email, $project->fresh()->created_by_email);
    }

    public function test_project_cannot_be_reassigned_to_its_current_owner(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create([
            'created_by_email' => $owner->email,
        ]);

        $this->actingAs($owner);

        try {
            app(ProjectOwnershipService::class)->reassign($project, $owner, $owner->id);
            $this->fail('The project was reassigned to its existing owner.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['Select a different user to reassign the project to.'],
                $exception->errors()['new_owner_ids'] ?? [],
            );
        }

        $this->assertTrue($project->fresh()->user->is($owner));
    }

    public function test_reassign_visibility_and_user_options_do_not_leak_email_addresses(): void
    {
        $owner = User::factory()->create([
            'name' => 'Alpha Owner',
            'email' => 'alpha-owner@example.com',
        ]);
        $otherUser = User::factory()->create([
            'name' => 'Beta User',
            'email' => 'beta-user@example.com',
        ]);
        $project = Project::factory()->for($owner)->create();

        $this->assertTrue(ProjectForm::canReassignProject($project, $owner));
        $this->assertFalse(ProjectForm::canReassignProject($project, $otherUser));

        $options = ProjectForm::reassignmentUserOptions();

        $this->assertSame('Alpha Owner', $options[$owner->id]);
        $this->assertSame('Beta User', $options[$otherUser->id]);
        $this->assertNotContains($owner->email, $options);
        $this->assertNotContains($otherUser->email, $options);
    }

    public function test_project_metadata_permissions_independently_control_saving_for_both_project_types(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        Http::fake();

        foreach ([false, true] as $isSalesforceProject) {
            $project = Project::factory()->for($user)->create([
                'salesforce_project' => $isSalesforceProject,
                'salesforce_id' => $isSalesforceProject ? '006000000000001AAA' : null,
                'created_by_email' => 'original@example.com',
                'date' => '2026-08-27',
            ]);

            foreach (['created_by_email' => 'projects.update-creator-email', 'date' => 'projects.update-date'] as $field => $permissionKey) {
                $project->update(['created_by_email' => 'original@example.com', 'date' => '2026-08-27']);
                $permission = Permission::where('key', $permissionKey)->firstOrFail();
                $user->permissionGroup->permissions()->attach($permission);

                $data = ['created_by_email' => 'edited@example.com', 'date' => '2026-11-01'];

                Livewire::test(ViewProject::class, ['record' => $project->id])
                    ->callAction('editProject', $data)
                    ->assertHasNoActionErrors();

                $project->refresh();
                $this->assertSame($field === 'created_by_email' ? 'edited@example.com' : 'original@example.com', $project->created_by_email);
                $this->assertSame($field === 'date' ? '2026-11-01' : '2026-08-27', $project->date->format('Y-m-d'));
                $this->assertSame($user->id, $project->user_id);

                $user->permissionGroup->permissions()->detach($permission);
            }
        }
    }

    public function test_project_cover_fields_accept_whole_numbers_and_reject_fractions(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $project = Project::factory()->for($admin)->create(['has_cover' => true, 'cover_1' => 5, 'cover_2' => 5, 'cover_3' => 0]);

        Livewire::test(ListProjects::class)
            ->callTableAction('editProject', $project, ['cover_1' => '7.5', 'cover_2' => '3.2', 'cover_3' => '0.5'])
            ->assertHasTableActionErrors(['cover_1' => 'multiple_of', 'cover_2' => 'multiple_of', 'cover_3' => 'multiple_of']);

        Livewire::test(ListProjects::class)
            ->callTableAction('editProject', $project, ['cover_1' => '7', 'cover_2' => '3', 'cover_3' => '0'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('7.00', $project->fresh()->cover_1);
    }

    public function test_project_details_save_preserves_metadata_without_permissions(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = Project::factory()->for($user)->create([
            'created_by_email' => 'original@example.com',
            'date' => '2026-08-27',
        ]);

        Livewire::test(ListProjects::class)
            ->callTableAction('editProject', $project, [
                'created_by_email' => 'forged@example.com',
                'date' => '2026-11-01',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame('original@example.com', $project->fresh()->created_by_email);
        $this->assertSame('2026-08-27', $project->fresh()->date->format('Y-m-d'));
    }

    public function test_standard_project_details_save_cannot_forge_the_creator_identity(): void
    {
        $owner = User::factory()->create([
            'email' => 'project-owner@example.com',
        ]);
        $project = Project::factory()->for($owner)->create([
            'created_by_email' => $owner->email,
        ]);

        $this->actingAs($owner);

        $normalised = ProjectForm::normaliseVisibilityData([
            'created_by_email' => 'forged@example.com',
            'visibility' => ProjectVisibility::Open->value,
        ], $project);

        $this->assertSame($owner->email, $normalised['created_by_email']);
    }

    public function test_project_table_shows_details_pencil_before_copy_action(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();

        Livewire::test(ListProjects::class)
            ->assertTableActionsExistInOrder(['editProject', 'duplicate'])
            ->assertTableActionVisible('editProject', $project)
            ->assertTableActionHasIcon('editProject', 'heroicon-o-pencil', $project)
            ->assertTableActionVisible('duplicate', $project);
    }

    public function test_locked_project_details_drawers_remain_visible_but_cannot_save(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Locked Details Project',
            'reference_number' => 'LOCKED-DETAILS',
        ]);

        $project->activeRevision->update([
            'validated' => true,
            'status' => ProjectRevisionStatus::Approved,
        ]);

        $data = [
            'name' => 'Should Not Save',
            'reference_number' => 'LOCKED-DETAILS',
            'customer_name' => $project->customer_name,
            'contractor' => $project->contractor,
            'site_location' => $project->site_location,
            'owner_email' => $project->owner_email,
            'created_by_email' => $project->created_by_email,
            'department' => $project->department,
            'date' => $project->date?->format('Y-m-d'),
            'revision' => $project->revision,
            'visibility' => $project->visibility->value,
            'branch_name' => $project->branch_name,
            'cover_percentage' => $project->cover_percentage,
            'value' => $project->value,
            'quote_notes' => $project->quote_notes,
            'internal_notes' => $project->internal_notes,
            'general_notes' => $project->general_notes,
        ];

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->assertActionVisible('editProject')
            ->callAction('editProject', $data)
            ->assertForbidden();

        Livewire::test(ListProjects::class)
            ->assertTableActionVisible('editProject', $project)
            ->callTableAction('editProject', $project, $data)
            ->assertForbidden();

        $this->assertSame('Locked Details Project', $project->fresh()->name);
    }

    public function test_approved_revision_lock_is_prominent_and_explains_blocked_actions(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Approved Lock Project',
        ]);
        $area = $project->activeRevision->areas()->first();

        $project->activeRevision->update([
            'validated' => true,
            'status' => ProjectRevisionStatus::Approved,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->assertSee('Approved Lock Project')
            ->assertSee('Approved - locked')
            ->call('notifyApprovedRevisionLocked')
            ->assertNotified('Revision locked');

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('addBlankLine', $area->id)
            ->assertOk()
            ->assertNotified('Revision locked');

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('renameArea', $area->id, 'Renamed Area')
            ->assertOk()
            ->assertNotified('Revision locked');

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('copyArea', $area->id)
            ->assertOk()
            ->assertNotified('Revision locked');

        $this->assertSame(0, $area->lines()->count());
        $this->assertNotSame('Renamed Area', $area->fresh()->name);
        $this->assertSame(1, $project->activeRevision->areas()->count());
    }

    public function test_admin_can_rename_an_area_from_the_areas_dialog(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $area = $project->activeRevision->areas()->first();
        $area->update(['name' => 'Original Area']);

        $areasDialog = view('filament.resources.projects.pages.areas-modal-content', [
            'areas' => $project->activeRevision->areas()->with('lines')->get(),
            'errors' => new ViewErrorBag,
        ])->render();

        $this->assertStringContainsString('wire:change="renameArea('.$area->id.', $event.target.value)"', $areasDialog);
        $this->assertStringContainsString('wire:click.stop="copyArea('.$area->id.')"', $areasDialog);
        $this->assertLessThan(
            strpos($areasDialog, 'title="Copy area"'),
            strpos($areasDialog, 'title="Delete area"'),
        );

        $component = Livewire::test(ViewProject::class, ['record' => $project->id])
            ->assertActionVisible('manageAreas')
            ->call('renameArea', $area->id, '  First Floor  ')
            ->assertSee('First Floor');

        $this->assertSame('First Floor', $area->fresh()->name);

        $component
            ->call('renameArea', $area->id, '   ')
            ->assertNotified('Area name required');

        $this->assertSame('First Floor', $area->fresh()->name);
    }

    public function test_admin_can_copy_an_area_with_its_product_lines(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $area = $project->activeRevision->areas()->first();
        $area->update(['name' => 'Reception']);
        $product = Product::factory()->create();
        $line = $area->lines()->create([
            'product_id' => $product->id,
            'code' => $product->sku,
            'ref' => 'RCP101',
            'description' => 'Reception fitting',
            'qty' => 4,
            'type' => ProjectLineType::Modified->value,
            'unit_price' => 24.50,
            'cover_1' => 10,
            'cover_2' => 5,
            'notes' => 'Copied area note',
            'status' => 'Priced',
            'approved' => true,
            'approved_at' => now(),
            'approved_by' => $admin->id,
            'validation_flagged' => true,
            'validation_note' => 'Review source line',
            'sort_order' => 0,
        ]);
        $project->activeRevision->update([
            'validated' => true,
            'validated_at' => now(),
            'validated_by' => $admin->id,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('copyArea', $area->id)
            ->assertSee('Reception - Copy');

        $areaCopy = $project->activeRevision->areas()
            ->where('name', 'Reception - Copy')
            ->firstOrFail();
        $lineCopy = $areaCopy->lines()->firstOrFail();

        $this->assertSame(1, $areaCopy->sort_order);
        $this->assertNotSame($line->id, $lineCopy->id);
        $this->assertSame($line->only([
            'product_id', 'code', 'ref', 'description', 'qty', 'type', 'unit_price',
            'cover_1', 'cover_2', 'cover_3', 'notes', 'status', 'sort_order',
        ]), $lineCopy->only([
            'product_id', 'code', 'ref', 'description', 'qty', 'type', 'unit_price',
            'cover_1', 'cover_2', 'cover_3', 'notes', 'status', 'sort_order',
        ]));
        $this->assertFalse($lineCopy->approved);
        $this->assertNull($lineCopy->approved_at);
        $this->assertNull($lineCopy->approved_by);
        $this->assertFalse($lineCopy->validation_flagged);
        $this->assertNull($lineCopy->validation_note);
        $this->assertFalse($project->activeRevision->fresh()->validated);
    }

    public function test_area_copy_requires_line_edit_permission_and_the_viewed_project_area(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $otherProject = Project::factory()->for($admin)->create();
        $otherArea = $otherProject->activeRevision->areas()->first();

        $this->assertLivewireCallFails(function () use ($project, $otherArea): void {
            Livewire::test(ViewProject::class, ['record' => $project->id])
                ->call('copyArea', $otherArea->id)->assertNotFound();
        });

        $this->assertSame(1, $project->activeRevision->areas()->count());

        $salesUser = User::factory()->sales()->create();
        $salesProject = Project::factory()->for($salesUser)->create();
        $salesArea = $salesProject->activeRevision->areas()->first();
        $this->actingAs($salesUser);

        Livewire::test(ViewProject::class, ['record' => $salesProject->id])
            ->call('copyArea', $salesArea->id)
            ->assertForbidden();

        $this->assertSame(1, $salesProject->activeRevision->areas()->count());
    }

    public function test_area_rename_requires_line_edit_permission_and_the_viewed_project_area(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $otherProject = Project::factory()->for($admin)->create();
        $otherArea = $otherProject->activeRevision->areas()->first();

        $this->assertLivewireCallFails(function () use ($project, $otherArea): void {
            Livewire::test(ViewProject::class, ['record' => $project->id])
                ->call('renameArea', $otherArea->id, 'Wrong Project')->assertNotFound();
        });

        $this->assertNotSame('Wrong Project', $otherArea->fresh()->name);

        $salesUser = User::factory()->sales()->create();
        $salesProject = Project::factory()->for($salesUser)->create();
        $salesArea = $salesProject->activeRevision->areas()->first();
        $this->actingAs($salesUser);

        Livewire::test(ViewProject::class, ['record' => $salesProject->id])
            ->call('renameArea', $salesArea->id, 'Forbidden Rename')
            ->assertForbidden();

        $this->assertNotSame('Forbidden Rename', $salesArea->fresh()->name);
    }

    public function test_stale_project_page_does_not_show_403_when_revision_was_approved_elsewhere(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Stale Lock Project',
        ]);
        $area = $project->activeRevision->areas()->first();

        $component = Livewire::test(ViewProject::class, ['record' => $project->id])
            ->assertSee('Stale Lock Project')
            ->assertDontSee('Approved - locked');

        $project->activeRevision->update([
            'validated' => true,
            'status' => ProjectRevisionStatus::Approved,
        ]);

        $component
            ->call('addBlankLine', $area->id)
            ->assertOk()
            ->assertNotified('Revision locked');

        $this->assertSame(0, $area->lines()->count());
    }

    public function test_project_list_hides_archived_projects_until_status_filter_requests_them(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $draftProject = Project::factory()->for($admin)->create([
            'status' => ProjectStatus::Draft,
        ]);

        $archivedProject = Project::factory()->for($admin)->create([
            'status' => ProjectStatus::Archived,
        ]);

        Livewire::test(ListProjects::class)
            ->assertCanSeeTableRecords([$draftProject])
            ->assertCanNotSeeTableRecords([$archivedProject])
            ->filterTable('status', [ProjectStatus::Archived])
            ->assertCanSeeTableRecords([$archivedProject])
            ->assertCanNotSeeTableRecords([$draftProject]);
    }

    public function test_archived_project_context_menu_restores_project_to_in_progress(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $activeProject = Project::factory()->for($admin)->create([
            'status' => ProjectStatus::InProgress,
        ]);
        $archivedProject = Project::factory()->for($admin)->create([
            'status' => ProjectStatus::Archived,
        ]);

        Livewire::test(ListProjects::class)
            ->filterTable('status', [ProjectStatus::Archived])
            ->assertTableActionVisible('restore', $archivedProject)
            ->assertTableActionHidden('archive', $archivedProject)
            ->assertTableActionHidden('delete', $archivedProject)
            ->callTableAction('restore', $archivedProject);

        $this->assertSame(ProjectStatus::InProgress, $archivedProject->fresh()->status);

        Livewire::test(ListProjects::class)
            ->resetTableFilters()
            ->assertTableActionHidden('restore', $activeProject)
            ->assertTableActionVisible('archive', $activeProject)
            ->assertTableActionVisible('delete', $activeProject);
    }

    public function test_group_can_be_granted_permission_to_delete_projects_permanently(): void
    {
        $technicalUser = User::factory()->technical()->create();
        $technicalUser->permissionGroup->permissions()->syncWithoutDetaching([
            Permission::where('key', 'projects.delete-permanently')->value('id'),
        ]);
        $this->actingAs($technicalUser);

        $project = Project::factory()->for($technicalUser)->create([
            'status' => ProjectStatus::InProgress,
        ]);

        Livewire::test(ListProjects::class)
            ->assertTableActionVisible('delete', $project)
            ->callTableAction('delete', $project);

        $this->assertDatabaseMissing('projects', ['id' => $project->id]);
    }

    public function test_user_without_permission_cannot_delete_projects_permanently(): void
    {
        $technicalUser = User::factory()->technical()->create();
        $this->actingAs($technicalUser);

        $project = Project::factory()->for($technicalUser)->create([
            'status' => ProjectStatus::InProgress,
        ]);

        $component = Livewire::test(ListProjects::class)
            ->assertTableActionHidden('delete', $project);

        $deleteAction = $component->instance()->getTable()->getAction('delete');
        $this->assertNotNull($deleteAction);
        $deleteAction->record($project);

        try {
            $deleteAction->call();
            $this->fail('The delete action should reject users without permanent project deletion permission.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertDatabaseHas('projects', ['id' => $project->id]);
    }

    public function test_user_without_project_detail_permission_cannot_restore_archived_project(): void
    {
        $technicalUser = User::factory()->technical()->create();
        $this->actingAs($technicalUser);

        $project = Project::factory()->for($technicalUser)->create([
            'status' => ProjectStatus::Archived,
        ]);

        $component = Livewire::test(ListProjects::class)
            ->filterTable('status', [ProjectStatus::Archived])
            ->assertCanSeeTableRecords([$project])
            ->assertTableActionHidden('restore', $project);

        $restoreAction = $component->instance()->getTable()->getAction('restore');
        $this->assertNotNull($restoreAction);
        $restoreAction->record($project);

        try {
            $restoreAction->call();
            $this->fail('The restore action should reject users without project detail permission.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame(ProjectStatus::Archived, $project->fresh()->status);
    }

    public function test_project_list_can_filter_by_owner_user_group(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $salesUser = User::factory()->sales()->create();
        $technicalUser = User::factory()->technical()->create();

        $salesProject = Project::factory()->for($salesUser)->create([
            'name' => 'Sales Owned Project',
        ]);
        $technicalProject = Project::factory()->for($technicalUser)->create([
            'name' => 'Technical Owned Project',
        ]);

        Livewire::test(ListProjects::class)
            ->filterTable('user_group', $salesUser->permission_group_id)
            ->assertCanSeeTableRecords([$salesProject])
            ->assertCanNotSeeTableRecords([$technicalProject]);
    }

    public function test_project_list_defaults_to_all_available_projects(): void
    {
        $user = User::factory()->sales()->create();
        $technicalUser = User::factory()->technical()->create();
        $primaryTeam = Team::create([
            'name' => 'Primary Team',
            'slug' => 'primary-team',
        ]);
        $secondaryTeam = Team::create([
            'name' => 'Secondary Team',
            'slug' => 'secondary-team',
        ]);
        $otherTeam = Team::create([
            'name' => 'Other Team',
            'slug' => 'other-team',
        ]);

        $primaryTeam->users()->attach($user);
        $secondaryTeam->users()->attach($user);

        $this->actingAs($user);

        $primaryTeamProject = Project::factory()->for($technicalUser)->create([
            'name' => 'Primary Team Project',
            'visibility' => ProjectVisibility::Team,
            'team_id' => $primaryTeam->id,
        ]);
        $secondaryTeamProject = Project::factory()->for($technicalUser)->create([
            'name' => 'Secondary Team Project',
            'visibility' => ProjectVisibility::Team,
            'team_id' => $secondaryTeam->id,
        ]);
        $otherTeamProject = Project::factory()->for($technicalUser)->create([
            'name' => 'Other Team Project',
            'visibility' => ProjectVisibility::Open,
            'team_id' => $otherTeam->id,
        ]);
        $ownPrivateProject = Project::factory()->for($user)->create([
            'name' => 'Own Private Project',
            'visibility' => ProjectVisibility::Private,
        ]);
        $otherPrivateProject = Project::factory()->for($technicalUser)->create([
            'name' => 'Other Private Project',
            'visibility' => ProjectVisibility::Private,
        ]);

        Livewire::test(ListProjects::class)
            ->assertCanSeeTableRecords([$primaryTeamProject, $secondaryTeamProject, $otherTeamProject, $ownPrivateProject])
            ->assertCanNotSeeTableRecords([$otherPrivateProject])
            ->filterTable('team', [$primaryTeam->id])
            ->assertCanSeeTableRecords([$primaryTeamProject])
            ->assertCanNotSeeTableRecords([$secondaryTeamProject, $otherTeamProject, $ownPrivateProject, $otherPrivateProject])
            ->filterTable('team', [])
            ->assertCanSeeTableRecords([$primaryTeamProject, $secondaryTeamProject, $otherTeamProject, $ownPrivateProject])
            ->assertCanNotSeeTableRecords([$otherPrivateProject]);
    }

    public function test_project_list_defaults_to_profile_project_list_team(): void
    {
        $user = User::factory()->sales()->create();
        $technicalUser = User::factory()->technical()->create();
        $primaryTeam = Team::create([
            'name' => 'Primary Team',
            'slug' => 'primary-team',
        ]);
        $secondaryTeam = Team::create([
            'name' => 'Secondary Team',
            'slug' => 'secondary-team',
        ]);
        $otherTeam = Team::create([
            'name' => 'Other Team',
            'slug' => 'other-team',
        ]);

        $primaryTeam->users()->attach($user);
        $secondaryTeam->users()->attach($user);
        $user->update(['project_list_team_id' => $primaryTeam->id]);

        $this->actingAs($user);

        $primaryTeamProject = Project::factory()->for($technicalUser)->create([
            'name' => 'Primary Team Project',
            'visibility' => ProjectVisibility::Team,
            'team_id' => $primaryTeam->id,
        ]);
        $secondaryTeamProject = Project::factory()->for($technicalUser)->create([
            'name' => 'Secondary Team Project',
            'visibility' => ProjectVisibility::Team,
            'team_id' => $secondaryTeam->id,
        ]);
        $otherTeamProject = Project::factory()->for($technicalUser)->create([
            'name' => 'Other Team Project',
            'visibility' => ProjectVisibility::Open,
            'team_id' => $otherTeam->id,
        ]);
        $ownPrivateProject = Project::factory()->for($user)->create([
            'name' => 'Own Private Project',
            'visibility' => ProjectVisibility::Private,
        ]);
        $otherPrivateProject = Project::factory()->for($technicalUser)->create([
            'name' => 'Other Private Project',
            'visibility' => ProjectVisibility::Private,
        ]);

        Livewire::test(ListProjects::class)
            ->assertCanSeeTableRecords([$primaryTeamProject])
            ->assertCanNotSeeTableRecords([$secondaryTeamProject, $otherTeamProject, $ownPrivateProject, $otherPrivateProject])
            ->filterTable('team', [$primaryTeam->id])
            ->assertCanSeeTableRecords([$primaryTeamProject])
            ->assertCanNotSeeTableRecords([$secondaryTeamProject, $otherTeamProject, $ownPrivateProject, $otherPrivateProject])
            ->filterTable('team', [])
            ->assertCanSeeTableRecords([$primaryTeamProject, $secondaryTeamProject, $otherTeamProject, $ownPrivateProject])
            ->assertCanNotSeeTableRecords([$otherPrivateProject]);
    }

    public function test_team_visibility_projects_are_visible_to_team_members(): void
    {
        $owner = User::factory()->sales()->create();
        $teamMember = User::factory()->sales()->create();
        $outsider = User::factory()->sales()->create();
        $team = Team::create([
            'name' => 'Specification Team',
            'slug' => 'specification-team',
        ]);
        $team->users()->attach($teamMember);

        $teamProject = Project::factory()->for($owner)->create([
            'name' => 'Team Visible Project',
            'visibility' => ProjectVisibility::Team,
            'team_id' => $team->id,
        ]);

        $this->actingAs($teamMember);

        Livewire::test(ListProjects::class)
            ->filterTable('user_group', null)
            ->assertCanSeeTableRecords([$teamProject]);

        $this->actingAs($outsider);

        Livewire::test(ListProjects::class)
            ->filterTable('user_group', null)
            ->assertCanNotSeeTableRecords([$teamProject]);
    }

    public function test_project_visibility_form_can_store_a_team_target(): void
    {
        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'Lighting Team',
            'slug' => 'lighting-team',
        ]);
        $team->users()->attach($user);

        $this->actingAs($user);

        $data = ProjectForm::normaliseVisibilityData([
            'visibility' => ProjectVisibility::Team->value,
            'team_id' => $team->id,
        ]);

        $this->assertSame(ProjectVisibility::Team->value, $data['visibility']);
        $this->assertSame($team->id, $data['team_id']);
    }

    public function test_project_status_tracks_draft_in_progress_and_approval_requested_states(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();

        $this->assertSame(ProjectStatus::Draft, $project->fresh()->status);

        $project->activeRevision->areas()->first()->lines()->create([
            'code' => 'STATUS-SKU',
            'description' => 'Status product',
            'qty' => 1,
            'type' => ProjectLineType::Standard->value,
            'unit_price' => 10,
            'sort_order' => 0,
        ]);

        $this->assertSame(ProjectStatus::InProgress, $project->fresh()->status);

        $project->fresh()->markApprovalRequested();

        $this->assertSame(ProjectStatus::ApprovalRequested, $project->fresh()->status);
    }

    public function test_admin_can_validate_the_active_project_revision(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Hospital Lighting',
            'customer_name' => 'Example Customer',
        ]);
        $groundFloor = $project->activeRevision->areas()->first();
        $firstFloor = ProjectArea::create([
            'project_id' => $project->id,
            'project_revision_id' => $project->active_revision_id,
            'name' => 'First Floor',
            'sort_order' => 1,
        ]);

        Product::factory()->create(['sku' => 'VALID-SKU', 'price' => 10]);

        $groundFloor->lines()->createMany([
            [
                'code' => 'VALID-SKU',
                'description' => 'First valid product',
                'qty' => 1,
                'unit_price' => 10,
                'type' => ProjectLineType::Standard->value,
                'sort_order' => 0,
            ],
            [
                'code' => 'valid-sku',
                'description' => 'Duplicate valid product',
                'qty' => 1,
                'unit_price' => 10,
                'type' => ProjectLineType::Standard->value,
                'sort_order' => 1,
            ],
            [
                'code' => 'MISSING-SKU',
                'description' => 'Missing product',
                'qty' => 1,
                'unit_price' => 10,
                'type' => ProjectLineType::Custom->value,
                'sort_order' => 2,
            ],
        ]);

        $firstFloor->lines()->create([
            'code' => 'VALID-SKU',
            'description' => 'Valid in another area',
            'qty' => 1,
            'unit_price' => 10,
            'type' => ProjectLineType::Standard->value,
            'sort_order' => 0,
        ]);

        Livewire::test(ValidationProject::class, ['record' => $project->id])
            ->assertSee('Hospital Lighting')
            ->assertSee('Example Customer')
            ->assertSee('P1')
            ->assertSee('2 unresolved issues')
            ->assertSeeText('SKU "VALID-SKU" appears 2 times in this area.')
            ->assertSeeText('SKU "MISSING-SKU" was not found in the product catalogue.')
            ->assertDontSee('Area: Ground Floor')
            ->assertDontSee('Area: First Floor');
    }

    public function test_run_validation_rechecks_project_lines(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $area = $project->activeRevision->areas()->first();

        $component = Livewire::test(ValidationProject::class, ['record' => $project->id])
            ->assertSee('No unresolved issues');

        $area->lines()->create([
            'code' => 'NEW-MISSING-SKU',
            'description' => 'New missing product',
            'qty' => 1,
            'unit_price' => 10,
            'type' => ProjectLineType::Custom->value,
            'sort_order' => 0,
        ]);

        $component
            ->call('runValidation')
            ->assertSee('1 unresolved issue')
            ->assertSeeText('SKU "NEW-MISSING-SKU" was not found in the product catalogue.');
    }

    public function test_validation_ignores_lines_from_historical_revisions(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $historicalRevision = ProjectRevision::create([
            'project_id' => $project->id,
            'revision_number' => 2,
            'created_by' => $admin->id,
        ]);
        $historicalArea = ProjectArea::create([
            'project_id' => $project->id,
            'project_revision_id' => $historicalRevision->id,
            'name' => 'Historical Area',
            'sort_order' => 0,
        ]);

        $historicalArea->lines()->create([
            'code' => 'HISTORICAL-MISSING-SKU',
            'description' => 'Historical missing product',
            'qty' => 1,
            'type' => ProjectLineType::Custom->value,
            'sort_order' => 0,
        ]);

        Livewire::test(ValidationProject::class, ['record' => $project->id])
            ->assertSee('No unresolved issues')
            ->assertDontSee('HISTORICAL-MISSING-SKU');
    }

    public function test_adding_products_populates_unit_price_from_product_price(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $area = $project->activeRevision->areas()->first();
        $product = Product::factory()->create([
            'sku' => 'PRICED-SKU',
            'product_name' => 'Priced Product',
            'description' => 'Priced Product Visual Description',
            'price' => 24.50,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->set('productPickerAreaId', $area->id)
            ->set('productSelections', [$product->id => ['qty' => 2]])
            ->call('addSelectedProducts');

        $this->assertDatabaseHas('project_lines', [
            'project_area_id' => $area->id,
            'product_id' => $product->id,
            'code' => 'PRICED-SKU',
            'description' => 'Priced Product Visual Description',
            'qty' => 2,
            'unit_price' => '24.50',
            'status' => 'Pending',
        ]);
    }

    public function test_admin_can_paste_products_into_an_area(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $area = $project->activeRevision->areas()->first();
        $existingLine = $area->lines()->create([
            'code' => 'EXISTING',
            'description' => 'Existing line',
            'qty' => 1,
            'type' => ProjectLineType::Custom->value,
            'sort_order' => 0,
        ]);
        $tabProduct = Product::factory()->create([
            'sku' => 'TAB-SKU',
            'product_name' => 'Tab Product',
            'description' => 'Tab Product Visual Description',
            'price' => 99.99,
        ]);
        $commaProduct = Product::factory()->create([
            'sku' => 'SECOND-SKU',
            'product_name' => 'Second Product',
            'description' => 'Second Product Visual Description',
            'price' => 88.88,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('openPasteProductsModal', $area->id)
            ->assertSet('pasteProductsModalOpen', true)
            ->set('pastedProductData', "2→TAB-SKU→\"Discarded quoted\nmultiline description\"→12.50\n3\tSECOND-SKU\tDiscarded description\t24.75\n1\tcustom-lower\tUnknown product\t5.00")
            ->call('addPastedProducts')
            ->assertSet('pasteProductsModalOpen', false);

        $lines = $area->lines()->orderBy('sort_order')->get();

        $this->assertCount(4, $lines);
        $this->assertSame($existingLine->id, $lines[0]->id);
        $this->assertSame('Unpriced', $lines[0]->status);

        $this->assertSame($tabProduct->id, $lines[1]->product_id);
        $this->assertSame('TAB-SKU', $lines[1]->code);
        $this->assertSame('Tab Product Visual Description', $lines[1]->description);
        $this->assertSame(2, $lines[1]->qty);
        $this->assertSame('12.50', $lines[1]->unit_price);
        $this->assertSame('Priced', $lines[1]->status);
        $this->assertSame(ProjectLineType::Standard, $lines[1]->type);

        $this->assertSame($commaProduct->id, $lines[2]->product_id);
        $this->assertSame('SECOND-SKU', $lines[2]->code);
        $this->assertSame('Second Product Visual Description', $lines[2]->description);
        $this->assertSame(3, $lines[2]->qty);
        $this->assertSame('24.75', $lines[2]->unit_price);
        $this->assertSame('Priced', $lines[2]->status);
        $this->assertSame(ProjectLineType::Standard, $lines[2]->type);

        $this->assertNull($lines[3]->product_id);
        $this->assertSame('CUSTOM-LOWER', $lines[3]->code);
        $this->assertSame(ProjectLineType::Custom, $lines[3]->type);
    }

    public function test_paste_products_updates_matching_lines_in_one_area(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $area = $project->activeRevision->areas()->first();
        $otherArea = ProjectArea::create([
            'project_id' => $project->id,
            'project_revision_id' => $project->active_revision_id,
            'name' => 'Other Area',
            'sort_order' => 1,
        ]);
        $existingLine = $area->lines()->create([
            'code' => 'MATCH-SKU',
            'description' => 'Old description',
            'qty' => 5,
            'type' => ProjectLineType::Custom->value,
            'unit_price' => 1.00,
            'status' => 'Pending',
            'sort_order' => 0,
        ]);
        $otherAreaLine = $otherArea->lines()->create([
            'code' => 'MATCH-SKU',
            'description' => 'Other area description',
            'qty' => 7,
            'type' => ProjectLineType::Custom->value,
            'unit_price' => 2.00,
            'status' => 'Pending',
            'sort_order' => 0,
        ]);
        $product = Product::factory()->create([
            'sku' => 'MATCH-SKU',
            'product_name' => 'Matched Product',
            'description' => 'Matched Product Description',
            'price' => 99.99,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('openPasteProductsModal', $area->id)
            ->set('pasteAcrossAllAreas', false)
            ->set('pastedProductData', "2\tMATCH-SKU\tDiscarded description\t12.50")
            ->call('addPastedProducts')
            ->assertSet('pasteProductsModalOpen', false);

        $this->assertSame(1, $area->lines()->count());

        $existingLine->refresh();
        $this->assertSame($product->id, $existingLine->product_id);
        $this->assertSame('Matched Product Description', $existingLine->description);
        $this->assertSame(2, $existingLine->qty);
        $this->assertSame('12.50', $existingLine->unit_price);
        $this->assertSame('Priced', $existingLine->status);
        $this->assertSame(ProjectLineType::Standard, $existingLine->type);

        $otherAreaLine->refresh();
        $this->assertSame('Other area description', $otherAreaLine->description);
        $this->assertSame(7, $otherAreaLine->qty);
        $this->assertSame('2.00', $otherAreaLine->unit_price);
        $this->assertSame('Pending', $otherAreaLine->status);
    }

    public function test_paste_products_across_all_areas_updates_without_changing_existing_quantities(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $area = $project->activeRevision->areas()->first();
        $otherArea = ProjectArea::create([
            'project_id' => $project->id,
            'project_revision_id' => $project->active_revision_id,
            'name' => 'Other Area',
            'sort_order' => 1,
        ]);
        $firstLine = $area->lines()->create([
            'code' => 'SHARED-SKU',
            'description' => 'First old description',
            'qty' => 4,
            'type' => ProjectLineType::Custom->value,
            'unit_price' => 1.00,
            'status' => 'Pending',
            'sort_order' => 0,
        ]);
        $secondLine = $otherArea->lines()->create([
            'code' => 'SHARED-SKU',
            'description' => 'Second old description',
            'qty' => 9,
            'type' => ProjectLineType::Custom->value,
            'unit_price' => 2.00,
            'status' => 'Pending',
            'sort_order' => 0,
        ]);
        $missingFromPaste = $otherArea->lines()->create([
            'code' => 'OLD-SKU',
            'description' => 'Missing from paste',
            'qty' => 1,
            'type' => ProjectLineType::Custom->value,
            'unit_price' => 3.00,
            'status' => 'Pending',
            'sort_order' => 1,
        ]);
        Product::factory()->create([
            'sku' => 'SHARED-SKU',
            'product_name' => 'Shared Product',
            'description' => 'Shared Product Description',
            'price' => 99.99,
        ]);
        $newProduct = Product::factory()->create([
            'sku' => 'NEW-SKU',
            'product_name' => 'New Product',
            'description' => 'New Product Description',
            'price' => 88.88,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('openPasteProductsModal', $area->id)
            ->assertSet('pasteAcrossAllAreas', true)
            ->set('pastedProductData', "2\tSHARED-SKU\tDiscarded description\t12.50\n3\tNEW-SKU\tDiscarded description\t24.75")
            ->call('addPastedProducts')
            ->assertSet('pasteProductsModalOpen', false);

        $firstLine->refresh();
        $secondLine->refresh();
        $missingFromPaste->refresh();

        $this->assertSame(4, $firstLine->qty);
        $this->assertSame(9, $secondLine->qty);
        $this->assertSame('12.50', $firstLine->unit_price);
        $this->assertSame('12.50', $secondLine->unit_price);
        $this->assertSame('Priced', $firstLine->status);
        $this->assertSame('Priced', $secondLine->status);
        $this->assertSame('Unpriced', $missingFromPaste->status);

        $this->assertDatabaseHas('project_lines', [
            'project_area_id' => $area->id,
            'product_id' => $newProduct->id,
            'code' => 'NEW-SKU',
            'description' => 'New Product Description',
            'qty' => 3,
            'unit_price' => '24.75',
            'status' => 'Priced',
        ]);
    }

    public function test_admin_can_paste_technical_products_by_area(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $existingArea = $project->activeRevision->areas()->first();
        $existingArea->lines()->create([
            'code' => 'OLD-SKU',
            'description' => 'Existing line',
            'qty' => 1,
            'type' => ProjectLineType::Custom->value,
            'sort_order' => 0,
        ]);
        $tabProduct = Product::factory()->create([
            'sku' => 'TAB-SKU',
            'product_name' => 'Tab Product',
            'description' => 'Tab Product Description',
            'price' => 12.34,
        ]);
        $fallbackProduct = Product::factory()->create([
            'sku' => 'FALLBACK-SKU',
            'product_name' => 'Fallback Product',
            'description' => 'Fallback Product Description',
            'price' => 34.56,
        ]);
        $commaProduct = Product::factory()->create([
            'sku' => 'COMMA-SKU',
            'product_name' => 'Comma Product',
            'description' => 'Comma Product Description',
            'price' => 56.78,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('openPasteProductsModal', $existingArea->id)
            ->set('pasteProductsMode', 'technical')
            ->set('pastedProductData', implode("\n", [
                "Ground Floor\t\t\t",
                'TAB-SKU→R1→2→Discarded pasted description',
                "FALLBACK-SKU\tFB\t5\t",
                "special-sku\t3\tPasted special description",
                '',
                'First Floor',
                'COMMA-SKU,REF2,4,Discarded comma description',
            ]))
            ->call('addPastedProducts')
            ->assertSet('pasteProductsModalOpen', false);

        $this->assertDatabaseMissing('project_areas', ['id' => $existingArea->id]);

        $areas = ProjectArea::where('project_revision_id', $project->active_revision_id)
            ->with('lines')
            ->orderBy('sort_order')
            ->get();

        $this->assertCount(2, $areas);
        $this->assertSame('Ground Floor', $areas[0]->name);
        $this->assertSame('First Floor', $areas[1]->name);

        $groundFloorLines = $areas[0]->lines;
        $this->assertCount(3, $groundFloorLines);
        $this->assertSame($tabProduct->id, $groundFloorLines[0]->product_id);
        $this->assertSame('TAB-SKU', $groundFloorLines[0]->code);
        $this->assertSame('R1', $groundFloorLines[0]->ref);
        $this->assertSame('Discarded pasted description', $groundFloorLines[0]->description);
        $this->assertSame(2, $groundFloorLines[0]->qty);
        $this->assertSame('12.34', $groundFloorLines[0]->unit_price);
        $this->assertSame(ProjectLineType::Standard, $groundFloorLines[0]->type);

        $this->assertSame($fallbackProduct->id, $groundFloorLines[1]->product_id);
        $this->assertSame('FALLBACK-SKU', $groundFloorLines[1]->code);
        $this->assertSame('FB', $groundFloorLines[1]->ref);
        $this->assertSame('Fallback Product Description', $groundFloorLines[1]->description);
        $this->assertSame(5, $groundFloorLines[1]->qty);
        $this->assertSame('34.56', $groundFloorLines[1]->unit_price);
        $this->assertSame(ProjectLineType::Standard, $groundFloorLines[1]->type);

        $this->assertNull($groundFloorLines[2]->product_id);
        $this->assertSame('SPECIAL-SKU', $groundFloorLines[2]->code);
        $this->assertNull($groundFloorLines[2]->ref);
        $this->assertSame('Pasted special description', $groundFloorLines[2]->description);
        $this->assertSame(3, $groundFloorLines[2]->qty);
        $this->assertNull($groundFloorLines[2]->unit_price);
        $this->assertSame(ProjectLineType::Custom, $groundFloorLines[2]->type);

        $firstFloorLine = $areas[1]->lines->first();
        $this->assertSame($commaProduct->id, $firstFloorLine->product_id);
        $this->assertSame('COMMA-SKU', $firstFloorLine->code);
        $this->assertSame('REF2', $firstFloorLine->ref);
        $this->assertSame(4, $firstFloorLine->qty);
        $this->assertSame('Discarded comma description', $firstFloorLine->description);
    }

    public function test_technical_paste_validates_before_replacing_existing_areas(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $existingArea = $project->activeRevision->areas()->first();
        $existingLine = $existingArea->lines()->create([
            'code' => 'OLD-SKU',
            'description' => 'Existing line',
            'qty' => 1,
            'type' => ProjectLineType::Custom->value,
            'sort_order' => 0,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('openPasteProductsModal', $existingArea->id)
            ->set('pasteProductsMode', 'technical')
            ->set('pastedProductData', "Ground Floor\nBROKEN-SKU\tREF\tbad\tDescription")
            ->call('addPastedProducts')
            ->assertSet('pasteProductsModalOpen', true)
            ->assertSet('pasteProductsError', 'Technical paste row 2 in "Ground Floor" is invalid: QTY must be a whole number greater than zero.');

        $this->assertDatabaseHas('project_areas', [
            'id' => $existingArea->id,
            'name' => $existingArea->name,
        ]);
        $this->assertDatabaseHas('project_lines', [
            'id' => $existingLine->id,
            'code' => 'OLD-SKU',
        ]);
    }

    public function test_technical_paste_preserves_existing_pricing_for_matching_lines(): void
    {
        $technical = User::factory()->technical()->create();
        $this->actingAs($technical);

        $project = Project::factory()->for($technical)->create();
        $existingArea = $project->activeRevision->areas()->first();
        $product = Product::factory()->create([
            'sku' => 'TAB-SKU',
            'product_name' => 'Tab Product',
            'description' => 'Tab Product Description',
            'price' => 12.34,
        ]);

        $existingArea->update(['name' => 'Ground Floor']);
        $existingArea->lines()->create([
            'product_id' => $product->id,
            'code' => 'TAB-SKU',
            'ref' => 'R1',
            'description' => 'Manual description',
            'qty' => 1,
            'type' => ProjectLineType::Standard->value,
            'unit_price' => 99.99,
            'cover_1' => '7.00',
            'cover_2' => '8.00',
            'cover_3' => '9.00',
            'sort_order' => 0,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('openPasteProductsModal', $existingArea->id)
            ->set('pasteProductsMode', 'technical')
            ->set('pastedProductData', implode("\n", [
                'Ground Floor',
                "TAB-SKU\tR1\t2\tManual description",
            ]))
            ->call('addPastedProducts')
            ->assertSet('pasteProductsModalOpen', false);

        $line = ProjectArea::where('project_revision_id', $project->active_revision_id)
            ->where('name', 'Ground Floor')
            ->firstOrFail()
            ->lines()
            ->firstOrFail();

        $this->assertSame('TAB-SKU', $line->code);
        $this->assertSame(2, $line->qty);
        $this->assertSame('99.99', $line->unit_price);
        $this->assertSame('7.00', $line->cover_1);
        $this->assertSame('8.00', $line->cover_2);
        $this->assertSame('9.00', $line->cover_3);
        $this->assertFalse($line->approved);

        $this->assertDatabaseHas('activity_logs', [
            'project_id' => $project->id,
            'action_type' => 'technical_paste.applied',
        ]);

        $log = ActivityLog::where('project_id', $project->id)
            ->where('action_type', 'technical_paste.applied')
            ->latest()
            ->firstOrFail();

        $this->assertSame(1, $log->payload['prices_preserved']);
        $this->assertSame(1, $log->payload['lines_added']);
    }

    public function test_project_line_status_reflects_validation_state(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $area = $project->activeRevision->areas()->first();

        $area->lines()->create([
            'code' => 'APPROVED-SKU',
            'description' => 'Approved product',
            'qty' => 1,
            'type' => ProjectLineType::Standard->value,
            'unit_price' => 10.00,
            'status' => 'Priced',
            'approved' => true,
            'approved_at' => now(),
            'approved_by' => $admin->id,
            'sort_order' => 0,
        ]);
        $area->lines()->create([
            'code' => 'PENDING-SKU',
            'description' => 'Pending product',
            'qty' => 1,
            'type' => ProjectLineType::Standard->value,
            'unit_price' => 12.00,
            'status' => 'Priced',
            'sort_order' => 1,
        ]);
        $area->lines()->create([
            'code' => 'FLAGGED-SKU',
            'description' => 'Flagged product',
            'qty' => 1,
            'type' => ProjectLineType::Standard->value,
            'unit_price' => 14.00,
            'status' => 'Priced',
            'approved' => true,
            'validation_flagged' => true,
            'sort_order' => 2,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->assertSee('Approved')
            ->assertSee('Pending')
            ->assertSee('Flagged')
            ->assertDontSee('Priced');
    }

    public function test_project_line_status_column_is_hidden_without_price_visibility(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = Project::factory()->for($user)->create();
        $area = $project->activeRevision->areas()->first();

        $area->lines()->create([
            'code' => 'HIDDEN-STATUS-SKU',
            'description' => 'Hidden status product',
            'qty' => 1,
            'type' => ProjectLineType::Standard->value,
            'unit_price' => 10.00,
            'status' => 'Pending',
            'sort_order' => 0,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->assertSee('HIDDEN-STATUS-SKU')
            ->assertSee('Notes')
            ->assertSee('20px 150px 65px 1fr')
            ->assertDontSeeHtml('<div>Status</div>')
            ->assertDontSee('Pending')
            ->assertDontSeeHtml('<div class="text-center">Price</div>');
    }

    public function test_schedule_pdf_generation_is_recorded_in_activity_logs(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'reference_number' => 'PDF-REF',
        ]);
        $revision = $project->activeRevision;

        $this->instance(ProjectSchedulePdfService::class, new class
        {
            public function filename(Project $project, ProjectRevision $revision, array $areaIds = []): string
            {
                return 'schedule-PDF-REF-P1.pdf';
            }

            public function builder(Project $project, ProjectRevision $revision, string $documentType = 'schedule', array $areaIds = []): object
            {
                return new class
                {
                    public function inline(string $filename): self
                    {
                        return $this;
                    }

                    public function toResponse($request)
                    {
                        return response('fake pdf');
                    }
                };
            }

            public function contentFromBuilder(object $builder): string
            {
                return AdminProjectResourceTest::pdfFixtureContent();
            }
        });

        $response = $this->get(route('projects.pdf.schedule', [
            'project' => $project,
            'revision' => $revision->id,
        ]));

        $response
            ->assertOk()
            ->assertDownload('schedule-PDF-REF-P1.pdf');

        $this->assertPdfPageCount($response->baseResponse->getFile()->getPathname(), 2);
        File::delete($response->baseResponse->getFile()->getPathname());

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'project_id' => $project->id,
            'action_type' => 'schedule_pdf.generated',
            'revision_number' => 1,
        ]);

        Livewire::test(ProjectHistory::class, ['record' => $project->id])
            ->assertSee('Generated schedule PDF')
            ->assertSee('schedule-PDF-REF-P1.pdf');
    }

    public function test_project_details_value_displays_as_currency_and_saves_as_a_number(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['value' => 13930]);

        $component = Livewire::test(ViewProject::class, ['record' => $project->id])
            ->mountAction('editProject');

        $this->assertSame('13,930.00', $component->instance()->mountedActions[0]['data']['value']);

        $component->setActionData(['value' => '24,567.80'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('24567.80', $project->fresh()->value);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->callAction('editProject', ['value' => '1,234'])
            ->assertHasNoActionErrors();
        $this->assertSame('1234.00', $project->fresh()->value);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->callAction('editProject', ['value' => '1,000,000,000.00'])
            ->assertHasActionErrors(['value' => 'max']);
        $this->assertSame('1234.00', $project->fresh()->value);
    }

    public function test_project_page_displays_revision_totals(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Totals Project',
        ]);
        $area = $project->activeRevision->areas()->first();
        $area->lines()->createMany([
            [
                'code' => 'CYP4310NWDM3VB3',
                'description' => 'First total line',
                'qty' => 2,
                'type' => ProjectLineType::Standard->value,
                'unit_price' => 10.00,
                'sort_order' => 0,
            ],
            [
                'code' => 'TOTAL-2',
                'description' => 'Second total line',
                'qty' => 3,
                'type' => ProjectLineType::Standard->value,
                'unit_price' => 7.50,
                'sort_order' => 1,
            ],
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->assertSee('Total Qty')
            ->assertSee('5')
            ->assertSee('Lines')
            ->assertSee('2 Lines')
            ->assertSee('2')
            ->assertSee('Project Total')
            ->assertSee('42.50')
            ->assertSee('CYP4310NWDM3VB3')
            ->assertSee('20px 150px 65px 1fr')
            ->assertSeeHtml('<div class="text-center">Qty</div>')
            ->assertSeeHtml('<div class="text-center">Price</div>')
            ->assertDontSee('Unit Price');
    }

    public function test_enabling_cover_defaults_to_added_for_an_existing_project(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'has_cover' => false,
            'cover_direction' => 'deducted',
        ]);

        $component = Livewire::test(ViewProject::class, ['record' => $project->id])
            ->mountAction('editProject')
            ->set('mountedActions.0.data.has_cover', true);

        $this->assertSame('added', $component->instance()->mountedActions[0]['data']['cover_direction']);
    }

    public function test_cover_net_is_always_lower_than_total_for_added_and_deducted_storage(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Cover Totals Project',
            'has_cover' => true,
            'cover_direction' => 'deducted',
            'cover_1' => '10.00',
            'cover_2' => null,
            'cover_3' => null,
        ]);
        $line = $project->activeRevision->areas()->first()->lines()->create([
            'code' => 'COVER-TOTAL',
            'description' => 'Cover total line',
            'qty' => 2,
            'type' => ProjectLineType::Standard->value,
            'unit_price' => 100.00,
            'sort_order' => 0,
        ]);

        $this->assertSame('100.00', $line->fresh()->unit_price);
        $this->assertSame(90.00, $line->netUnitPriceForProject($project));
        $this->assertSame(100.00, $line->totalUnitPriceForProject($project));

        $deductedComponent = Livewire::test(ViewProject::class, ['record' => $project->id]);
        $this->assertSame(180.00, $deductedComponent->instance()->getRevisionTotals()['net_value']);
        $this->assertSame(200.00, $deductedComponent->instance()->getRevisionTotals()['value']);
        $deductedComponent
            ->assertSee('20px 150px 65px 1fr')
            ->assertSeeHtml('<div class="text-right">Net</div>')
            ->assertSeeHtml('<div class="text-center">Price</div>');
        $deductedComponent->assertDontSee('£90.00');

        $project->update(['cover_direction' => 'added']);
        $line->update(['unit_price' => 90.00]);
        $project->refresh();
        $line->refresh();

        $this->assertSame('90.00', $line->unit_price);
        $this->assertSame(90.00, $line->netUnitPriceForProject($project));
        $this->assertSame(100.00, $line->totalUnitPriceForProject($project));

        $addedComponent = Livewire::test(ViewProject::class, ['record' => $project->id]);
        $this->assertSame(180.00, $addedComponent->instance()->getRevisionTotals()['net_value']);
        $this->assertSame(200.00, $addedComponent->instance()->getRevisionTotals()['value']);

        $html = $addedComponent->html();
        $this->assertLessThan(strpos($html, 'Project Total'), strpos($html, 'Net Project Total'));
        $this->assertStringContainsString('<div class="text-center">Net</div>', $html);
        $this->assertStringContainsString('<div class="text-right">Price</div>', $html);
        $this->assertLessThan(strpos($html, '>Price</div>'), strpos($html, '>Net</div>'));
        $addedComponent->assertDontSee('£100.00');

        $project->activeRevision->update([
            'validated' => true,
            'validated_at' => now(),
            'validated_by' => $admin->id,
            'status' => ProjectRevisionStatus::Approved,
        ]);

        $csvResponse = $this->get(route('projects.export.csv', [
            'project' => $project,
            'revision' => $project->active_revision_id,
        ]));
        $csvResponse->assertOk();
        $csv = $csvResponse->streamedContent();
        $this->assertStringContainsString('COVER-TOTAL', $csv);
        $this->assertStringContainsString('100.00,200.00', $csv);

        $quoteHtml = view('pdfs.schedule', [
            'project' => $project->fresh(['user']),
            'revision' => $project->activeRevision,
            'areas' => $project->activeRevision->areas()->with('lines')->get(),
            'showPrices' => true,
            'documentTitle' => 'Lighting Quote',
        ])->render();
        $this->assertStringContainsString('£100.00', $quoteHtml);
        $this->assertStringContainsString('£200.00', $quoteHtml);
    }

    public function test_admin_can_view_output_options_for_the_active_revision(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Output Project',
            'reference_number' => 'OUT-001',
        ]);

        Livewire::test(OutputProject::class, ['record' => $project->id])
            ->assertSee('Output Project')
            ->assertSee('Open')
            ->assertSee('P1')
            ->assertSee('Quote status')
            ->assertSee('Approval Required')
            ->assertSee('Validation')
            ->assertSee('Not passed')
            ->assertSee('All outputs include links to product datasheets.')
            ->assertSee('Generate a document')
            ->assertSee('Quote PDF')
            ->assertDontSee('Include legal page')
            ->assertSee('Schedule PDF')
            ->assertSee('Download as CSV')
            ->assertSee(e(route('projects.pdf.schedule', [
                'project' => $project,
                'revision' => $project->active_revision_id,
                'salesforce_upload' => true,
            ])), false)
            ->assertSee(route('projects.export.unpriced-csv', [
                'project' => $project,
                'revision' => $project->active_revision_id,
            ]), false);
    }

    public function test_quote_output_skips_the_tender_dialog_when_the_project_has_no_tenders(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $project->activeRevision->update([
            'validated' => true,
            'validated_at' => now(),
            'validated_by' => $admin->id,
            'status' => ProjectRevisionStatus::Approved,
        ]);

        Livewire::test(OutputProject::class, ['record' => $project->id])
            ->assertSee('x-on:click="generateQuote()"', false)
            ->assertDontSee('Choose Tenders')
            ->assertDontSee('Include Cover sheet to Customer');
    }

    public function test_quote_output_shows_the_tender_dialog_when_the_project_has_tenders(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        ProjectTender::create([
            'project_id' => $project->id,
            'salesforce_account_id' => '001000000000001AAA',
            'account_name' => 'Example Contractor',
            'is_primary' => true,
            'created_by_id' => $admin->id,
        ]);

        Livewire::test(OutputProject::class, ['record' => $project->id])
            ->assertSee('Choose Tenders')
            ->assertSee('Example Contractor');
    }

    public function test_quote_cover_is_disabled_server_side_when_the_project_has_no_tenders(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'reference_number' => 'NO-TENDER-COVER',
        ]);
        $project->activeRevision->update([
            'validated' => true,
            'validated_at' => now(),
            'validated_by' => $admin->id,
            'status' => ProjectRevisionStatus::Approved,
        ]);

        $pdfService = new class extends ProjectSchedulePdfService
        {
            public bool $includeCover = true;

            public function quoteFilename(Project $project, ProjectRevision $revision, mixed $tender = null, array $areaIds = []): string
            {
                return 'no-tender-cover.pdf';
            }

            public function quoteContent(Project $project, ProjectRevision $revision, mixed $tender = null, bool $includeCover = true, array $areaIds = [], bool $includeDatasheetLinks = true, bool $mergeAreas = false): string
            {
                $this->includeCover = $includeCover;

                return AdminProjectResourceTest::pdfFixtureContent();
            }
        };

        $this->instance(ProjectSchedulePdfService::class, $pdfService);

        $response = $this->postJson(route('projects.pdf.quote.prepare', [
            'project' => $project,
            'revision' => $project->active_revision_id,
        ]), [
            'include_cover' => true,
        ]);

        $response->assertOk();
        $this->assertFalse($pdfService->includeCover);
        $this->assertDatabaseHas(ActivityLog::class, [
            'project_id' => $project->id,
            'action_type' => 'quote_pdf.generated',
        ]);
        $this->assertFalse((bool) ActivityLog::query()
            ->where('project_id', $project->id)
            ->where('action_type', 'quote_pdf.generated')
            ->latest('id')
            ->value('payload->include_cover'));

        $tender = ProjectTender::create([
            'project_id' => $project->id,
            'salesforce_account_id' => '001000000000002AAA',
            'account_name' => 'Cover Contractor',
            'is_primary' => true,
            'created_by_id' => $admin->id,
        ]);

        $response = $this->postJson(route('projects.pdf.quote.prepare', [
            'project' => $project,
            'revision' => $project->active_revision_id,
        ]), [
            'include_cover' => true,
            'tender_id' => $tender->id,
        ]);

        $response->assertOk();
        $this->assertTrue($pdfService->includeCover);
    }

    public function test_quote_generation_rejects_a_tender_from_another_project(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $project->activeRevision->update([
            'validated' => true,
            'validated_at' => now(),
            'validated_by' => $admin->id,
            'status' => ProjectRevisionStatus::Approved,
        ]);

        $otherProject = Project::factory()->for($admin)->create();
        $otherTender = ProjectTender::create([
            'project_id' => $otherProject->id,
            'salesforce_account_id' => '001000000000003AAA',
            'account_name' => 'Wrong Project Contractor',
            'is_primary' => true,
            'created_by_id' => $admin->id,
        ]);

        $this->postJson(route('projects.pdf.quote.prepare', [
            'project' => $project,
            'revision' => $project->active_revision_id,
        ]), [
            'include_cover' => true,
            'tender_id' => $otherTender->id,
        ])->assertNotFound();

        $this->assertDatabaseMissing(ActivityLog::class, [
            'project_id' => $project->id,
            'action_type' => 'quote_pdf.generated',
        ]);
    }

    public function test_pdf_template_shows_sales_engineer_and_line_columns_in_requested_order(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'reference_number' => 'PDF-COLUMNS',
            'owner_email' => 'sales.engineer@example.com',
        ]);
        $area = $project->activeRevision->areas()->first();
        $area->lines()->create([
            'code' => 'ORDER-SKU',
            'ref' => 'A1',
            'description' => 'Column order product',
            'qty' => 7,
            'type' => ProjectLineType::Standard->value,
            'unit_price' => 12.34,
            'sort_order' => 0,
        ]);

        $html = view('pdfs.schedule', [
            'project' => $project->fresh(['user']),
            'revision' => $project->activeRevision,
            'areas' => $project->activeRevision->areas()->with('lines')->get(),
            'showPrices' => true,
            'documentTitle' => 'Lighting Quote',
            'salesEngineerName' => 'Jamie Engineer',
            'salesEngineerEmail' => 'sales.engineer@example.com',
        ])->render();

        $this->assertStringContainsString('Sales Engineer: </span><span class="ref-val">Jamie Engineer</span>', $html);
        $this->assertStringContainsString('Email: </span><span class="ref-val">sales.engineer@example.com</span>', $html);
        $this->assertStringContainsString('Rev: </span><span class="ref-val">P1</span>', $html);
        $this->assertStringContainsString('Revision:</span> P1', $html);
        $this->assertStringNotContainsString('Generated: </span><span class="ref-val">', $html);

        $this->assertLessThan(strpos($html, '<th class="col-qty">Qty</th>'), strpos($html, '<th class="col-ref">Ref</th>'));
        $this->assertLessThan(strpos($html, '<th class="col-code">Code</th>'), strpos($html, '<th class="col-qty">Qty</th>'));
        $this->assertLessThan(strpos($html, '<th class="col-desc">Description</th>'), strpos($html, '<th class="col-code">Code</th>'));
    }

    public function test_quote_and_schedule_show_the_generation_date_and_salesforce_owner_mobile(): void
    {
        $this->travelTo(now()->setDateTime(2026, 11, 17, 10, 0));
        $project = Project::factory()->create([
            'date' => '2026-06-18',
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
            'branch_name' => 'Stored Branch',
        ]);
        $salesforce = new class extends SalesforceService
        {
            public ?string $phone = '07961 805168';

            public function getOpportunityOwner(string $opportunityId): ?array
            {
                return [
                    'id' => '005000000000001AAA',
                    'name' => 'Jamie Engineer',
                    'email' => 'jamie.engineer@example.com',
                    'mobile_phone' => $this->phone,
                ];
            }
        };
        $this->instance(SalesforceService::class, $salesforce);

        foreach (['schedule', 'quote'] as $documentType) {
            $html = app(ProjectSchedulePdfService::class)->builder($project, $project->activeRevision, $documentType)->getHtml();
            $this->assertStringContainsString('Date: </span><span class="ref-val">17<sup>th</sup> Nov 2026</span>', $html);
            $this->assertStringNotContainsString('18<sup>th</sup> Jun 2026', $html);
            $this->assertStringContainsString('Sales Engineer: </span><span class="ref-val">Jamie Engineer</span>', $html);
            $this->assertStringContainsString('Email: </span><span class="ref-val">jamie.engineer@example.com</span>', $html);
            $this->assertStringContainsString('Phone: </span><span class="ref-val">07961 805168</span>', $html);
        }

        $salesforce->phone = null;

        foreach (['schedule', 'quote'] as $documentType) {
            $html = app(ProjectSchedulePdfService::class)->builder($project, $project->activeRevision, $documentType)->getHtml();
            $this->assertStringContainsString('Phone: </span><span class="ref-val">-</span>', $html);
        }

        $this->assertSame('2026-06-18', $project->fresh()->date->toDateString());
    }

    public function test_pdf_builder_continues_when_salesforce_owner_lookup_throws_an_exception(): void
    {
        $admin = User::factory()->admin()->create();
        $project = Project::factory()->for($admin)->create([
            'reference_number' => 'PDF-SF-FALLBACK',
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
            'owner_email' => 'stored.owner@example.com',
            'branch_name' => 'Stored Branch',
        ]);

        $this->instance(SalesforceService::class, new class extends SalesforceService
        {
            public function getOpportunityOwner(string $opportunityId): ?array
            {
                throw new \RuntimeException('Salesforce connection failed');
            }
        });
        Log::spy();

        $builder = app(ProjectSchedulePdfService::class)->builder($project, $project->activeRevision);

        $this->assertNotNull($builder);
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $message === 'Salesforce owner lookup failed during PDF generation'
                && $context['project_id'] === $project->id
                && $context['salesforce_id'] === '006000000000001AAA');
    }

    public function test_pdf_builder_continues_when_salesforce_branch_lookup_throws_an_exception(): void
    {
        $admin = User::factory()->admin()->create();
        $project = Project::factory()->for($admin)->create([
            'reference_number' => 'PDF-SF-BRANCH-FALLBACK',
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
            'branch_name' => null,
        ]);

        $this->instance(SalesforceService::class, new class extends SalesforceService
        {
            public function getOpportunityOwner(string $opportunityId): ?array
            {
                return null;
            }

            public function getOpportunityBranch(string $opportunityId): ?string
            {
                throw new \RuntimeException('Salesforce branch field is unavailable');
            }
        });
        Log::spy();

        $builder = app(ProjectSchedulePdfService::class)->builder($project, $project->activeRevision);

        $this->assertNotNull($builder);
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $message === 'Salesforce branch lookup failed during PDF generation'
                && $context['project_id'] === $project->id
                && $context['salesforce_id'] === '006000000000001AAA');
    }

    public function test_pdf_can_merge_only_selected_areas_with_combined_totals(): void
    {
        $project = Project::factory()->create();
        $revision = $project->activeRevision;
        $first = $revision->areas()->first();
        $first->update(['name' => 'First selected area', 'sort_order' => 1]);
        $second = $revision->areas()->create(['project_id' => $project->id, 'name' => 'Second selected area', 'sort_order' => 2]);
        $excluded = $revision->areas()->create(['project_id' => $project->id, 'name' => 'Excluded area', 'sort_order' => 3]);
        $first->lines()->create(['code' => 'FIRST-LINE', 'qty' => 2, 'unit_price' => 10, 'sort_order' => 1]);
        $first->lines()->create(['code' => null, 'sort_order' => 2]);
        $second->lines()->create(['code' => 'SECOND-LINE', 'qty' => 3, 'unit_price' => 20, 'sort_order' => 1, 'notes' => 'Merged line note']);
        $second->lines()->create(['code' => 'EACH-LINE', 'qty_is_each' => true, 'unit_price' => 999, 'sort_order' => 2]);
        $excluded->lines()->create(['code' => 'EXCLUDED-LINE', 'qty' => 100, 'unit_price' => 100]);
        $service = app(ProjectSchedulePdfService::class);

        foreach (['schedule', 'quote'] as $documentType) {
            $builder = $documentType === 'quote'
                ? $service->quoteBuilder($project, $revision, [$second->id, $first->id], true, true)
                : $service->builder($project, $revision, $documentType, [$second->id, $first->id], true, true);
            $html = $builder->getHtml();
            $this->assertSame(1, substr_count($html, '<table class="line-table">'));
            $this->assertStringContainsString('<span class="area-name">All Areas</span>', $html);
            $this->assertStringContainsString('4 Lines', $html);
            $this->assertStringContainsString('Qty 5', $html);
            $this->assertStringContainsString('Merged line note', $html);
            $this->assertStringContainsString('Each', $html);
            $this->assertStringNotContainsString('First selected area', $html);
            $this->assertStringNotContainsString('Second selected area', $html);
            $this->assertStringNotContainsString('EXCLUDED-LINE', $html);
            $this->assertLessThan(strpos($html, 'SECOND-LINE'), strpos($html, 'FIRST-LINE'));

            if ($documentType === 'quote') {
                $this->assertStringContainsString($project->formatCurrency(80), $html);
            } else {
                $this->assertStringNotContainsString($project->formatCurrency(80), $html);
            }

            $separateHtml = $service->builder($project, $revision, $documentType, [$first->id, $second->id])->getHtml();
            $this->assertSame(2, substr_count($separateHtml, '<table class="line-table">'));
            $this->assertStringNotContainsString('<span class="area-name">All Areas</span>', $separateHtml);
        }

        $this->assertSame('First selected area', $first->fresh()->name);
        $this->assertSame(2, $first->lines()->count());
        $this->assertSame(2, $second->lines()->count());
    }

    public function test_pdf_empty_references_show_a_centred_em_dash(): void
    {
        $project = Project::factory()->create();
        $area = $project->activeRevision->areas()->first();

        foreach ([null, '', '   ', '0', 'A1'] as $reference) {
            $area->lines()->create([
                'code' => 'REF-TEST',
                'ref' => $reference,
                'qty' => 1,
                'unit_price' => 10,
            ]);
        }

        $area->lines()->create(['code' => null, 'ref' => null]);

        foreach (['schedule', 'quote'] as $documentType) {
            $html = app(ProjectSchedulePdfService::class)
                ->builder($project, $project->activeRevision, $documentType)->getHtml();

            $this->assertSame(3, substr_count($html, '<td class="col-ref col-ref-empty">—</td>'));
            $this->assertStringContainsString('.col-ref-empty { text-align: center; }', $html);
            $this->assertStringContainsString('<td class="col-ref">0</td>', $html);
            $this->assertStringContainsString('<td class="col-ref">A1</td>', $html);
            $this->assertStringContainsString('<td class="col-ref">&nbsp;</td>', $html);
        }
    }

    public function test_no_offer_special_appears_on_quotes_and_schedules(): void
    {
        $project = Project::factory()->create();
        $project->activeRevision->areas()->first()->lines()->create([
            'code' => 'NO OFFER',
            'ref' => 'A26',
            'description' => 'No equivalent Tamlite offering available.',
            'qty' => 0,
            'unit_price' => 0,
        ]);

        foreach (['schedule', 'quote'] as $documentType) {
            $html = app(ProjectSchedulePdfService::class)
                ->builder($project, $project->activeRevision, $documentType)->getHtml();

            $this->assertStringContainsString('NO OFFER', $html);
            $this->assertStringContainsString('A26', $html);
            $this->assertStringContainsString('No equivalent Tamlite offering available.', $html);
        }
    }

    public function test_pdf_datasheet_links_column_can_be_removed_for_schedule_and_quote(): void
    {
        $project = Project::factory()->create();
        $product = Product::factory()->create(['sku' => 'DS-LINK-TEST']);
        $project->activeRevision->areas()->first()->lines()->create([
            'code' => $product->sku,
            'description' => 'Datasheet link test',
            'qty' => 2,
            'unit_price' => 10,
            'notes' => 'Keep this note visible',
        ]);
        $service = app(ProjectSchedulePdfService::class);

        foreach (['schedule', 'quote'] as $documentType) {
            $defaultHtml = $service->builder($project, $project->activeRevision, $documentType)->getHtml();
            $this->assertStringContainsString('<th class="col-ds">Datasheet</th>', $defaultHtml);
            $this->assertStringContainsString('data-sheet/DS-LINK-TEST', $defaultHtml);

            $withoutLinks = $documentType === 'quote'
                ? $service->quoteBuilder($project, $project->activeRevision, [], false)->getHtml()
                : $service->builder($project, $project->activeRevision, $documentType, [], false)->getHtml();
            $this->assertStringNotContainsString('<th class="col-ds">', $withoutLinks);
            $this->assertStringNotContainsString('<td class="col-ds">', $withoutLinks);
            $this->assertStringNotContainsString('data-sheet/DS-LINK-TEST', $withoutLinks);
            $this->assertStringContainsString('Keep this note visible', $withoutLinks);
            $this->assertStringContainsString('colspan="'.($documentType === 'quote' ? 6 : 4).'" class="area-header-cell"', $withoutLinks);
        }
    }

    public function test_output_pdf_datasheet_link_switches_default_on_and_are_independent(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create();
        $component = Livewire::test(OutputProject::class, ['record' => $project->id])
            ->assertSet('includeQuoteDatasheetLinks', true)
            ->assertSet('includeScheduleDatasheetLinks', true)
            ->assertSee('Include Links to Datasheets');

        $component->set('includeScheduleDatasheetLinks', false);
        $this->assertStringContainsString('include_datasheet_links=0', $component->instance()->getSchedulePdfUrl());
        $this->assertStringNotContainsString('include_datasheet_links=0', $component->instance()->getQuotePdfUrl());

        $component->set('includeQuoteDatasheetLinks', false)->set('includeQuoteDatasheets', true);
        $this->assertStringContainsString('include_datasheet_links=0', $component->instance()->getQuotePdfUrl());
        $this->assertStringContainsString('include_datasheets=1', $component->instance()->getQuotePdfUrl());
    }

    public function test_output_pdf_urls_include_datasheet_flag_when_enabled(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'reference_number' => 'DS-URL',
        ]);
        $project->activeRevision->update([
            'validated' => true,
            'validated_at' => now(),
            'validated_by' => $admin->id,
            'status' => ProjectRevisionStatus::Approved,
        ]);

        $component = Livewire::test(OutputProject::class, ['record' => $project->id]);

        $this->assertStringNotContainsString('include_datasheets', $component->instance()->getSchedulePdfUrl());
        $this->assertStringContainsString('include_legal_page=0', $component->instance()->getQuotePdfUrl());

        $component
            ->set('includeScheduleDatasheets', true)
            ->set('includeQuoteDatasheets', true);

        $this->assertStringContainsString('include_datasheets=1', $component->instance()->getSchedulePdfUrl());
        $this->assertStringContainsString('include_datasheets=1', $component->instance()->getQuotePdfUrl());
        $this->assertStringContainsString('include_legal_page=0', $component->instance()->getQuotePdfUrl());
    }

    public function test_pdf_progress_endpoint_returns_only_the_authenticated_users_progress(): void
    {
        $admin = User::factory()->admin()->create();
        $otherUser = User::factory()->create();
        $token = 'progress-token-123';

        Cache::put('pdf-progress:'.$admin->id.':'.$token, [
            'percent' => 54,
            'message' => 'Page 2 of 5 generated.',
            'complete' => false,
        ], now()->addMinutes(5));

        Cache::put('pdf-progress:'.$otherUser->id.':'.$token, [
            'percent' => 99,
            'message' => 'Wrong user progress.',
            'complete' => true,
        ], now()->addMinutes(5));

        $this->actingAs($admin)
            ->getJson(route('pdf.progress', ['token' => $token]))
            ->assertOk()
            ->assertExactJson([
                'percent' => 54,
                'message' => 'Page 2 of 5 generated.',
                'complete' => false,
            ]);
    }

    public function test_schedule_pdf_can_append_remote_datasheets(): void
    {
        config([
            'services.datasheets.endpoint' => 'https://tamlite.co.uk/ci_index.php/download_schedule',
            'services.datasheets.public_base_url' => 'https://tamlite.co.uk/pdfmerge',
        ]);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Datasheet Project',
            'reference_number' => 'DS-001',
        ]);
        $area = $project->activeRevision->areas()->first();
        $product = Product::factory()->create([
            'site' => 'tamlite',
            'sku' => 'TAM-SKU',
        ]);

        $area->lines()->createMany([
            [
                'product_id' => $product->id,
                'code' => 'TAM-SKU',
                'ref' => 'A1',
                'description' => 'Tamlite line',
                'qty' => 2,
                'type' => ProjectLineType::Standard->value,
                'notes' => 'Fit near door',
                'sort_order' => 0,
            ],
            [
                'code' => 'CUSTOM-SKU',
                'ref' => '',
                'description' => 'Custom line',
                'qty' => 1,
                'type' => ProjectLineType::Custom->value,
                'notes' => null,
                'sort_order' => 1,
            ],
        ]);

        $this->instance(ProjectSchedulePdfService::class, new class
        {
            public function filename(Project $project, ProjectRevision $revision, array $areaIds = []): string
            {
                return 'schedule-DS-001-P1.pdf';
            }

            public function builder(Project $project, ProjectRevision $revision, string $documentType = 'schedule', array $areaIds = []): object
            {
                return new class
                {
                    public function inline(string $filename): self
                    {
                        return $this;
                    }

                    public function toResponse($request)
                    {
                        return response('fake pdf');
                    }
                };
            }

            public function contentFromBuilder(object $builder): string
            {
                return AdminProjectResourceTest::pdfFixtureContent();
            }
        });

        $datasheetDownloadAttempts = 0;

        Http::fake(function (Request $request) use (&$datasheetDownloadAttempts) {
            if ($request->url() === 'https://tamlite.co.uk/ci_index.php/download_schedule') {
                return Http::response(str_repeat(' ', 1024).implode("\n", [
                    '{"step":0,"total":2,"message":"Page 0 of 2 generated."}',
                    '{"step":1,"total":2,"message":"Page 1 of 2 generated."}',
                    '{"complete":true,"message":"Processing completed!","filename":"datasheet-project.pdf"}',
                ]));
            }

            if ($request->url() === 'https://tamlite.co.uk/pdfmerge/datasheet-project.pdf') {
                $datasheetDownloadAttempts++;

                if ($datasheetDownloadAttempts === 1) {
                    return Http::response([], 503);
                }

                return Http::response(self::pdfFixtureContent(), 200, [
                    'Content-Type' => 'application/pdf',
                ]);
            }

            return Http::response([], 500);
        });

        $response = $this->get(route('projects.pdf.schedule', [
            'project' => $project,
            'revision' => $project->active_revision_id,
            'include_datasheets' => true,
        ]));

        $response
            ->assertOk()
            ->assertDownload('schedule-DS-001-P1-with-datasheets.pdf');

        $this->assertPdfPageCount($response->baseResponse->getFile()->getPathname(), 3);
        File::delete($response->baseResponse->getFile()->getPathname());

        $datasheetRequest = Http::recorded()
            ->map(fn (array $record) => $record[0])
            ->first(fn (Request $request): bool => $request->url() === 'https://tamlite.co.uk/ci_index.php/download_schedule');

        $this->assertNotNull($datasheetRequest);
        $this->assertFalse($datasheetRequest->isJson());
        $this->assertSame('datasheet-project', $datasheetRequest->data()['project_slug']);
        $this->assertSame(1, $datasheetRequest->data()['project_version']);
        $this->assertSame('Datasheet Project', $datasheetRequest->data()['info_project_name']);
        $this->assertSame('DS-001', $datasheetRequest->data()['info_project_id']);
        $this->assertTrue($datasheetRequest->data()['include_datasheets']);
        $this->assertFalse($datasheetRequest->data()['include_schedule']);
        $this->assertSame(2, $datasheetDownloadAttempts);
        $this->assertJson($datasheetRequest->data()['skus']);
        $this->assertSame([
            [
                'qty' => 2,
                'sku' => 'TAM-SKU',
                'ref' => 'A1',
                'note' => 'Fit near door',
                'brand' => 'Tamlite',
            ],
            [
                'qty' => 1,
                'sku' => 'CUSTOM-SKU',
                'ref' => '',
                'note' => null,
                'brand' => 'Custom',
            ],
        ], json_decode($datasheetRequest->data()['skus'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_quote_pdf_can_append_remote_datasheets(): void
    {
        config([
            'services.datasheets.endpoint' => 'https://tamlite.co.uk/ci_index.php/download_schedule',
            'services.datasheets.public_base_url' => 'https://tamlite.co.uk/pdfmerge',
        ]);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Quote Datasheet Project',
            'reference_number' => 'QDS-001',
        ]);
        $project->activeRevision->update([
            'validated' => true,
            'validated_at' => now(),
            'validated_by' => $admin->id,
            'status' => ProjectRevisionStatus::Approved,
        ]);

        $this->instance(ProjectSchedulePdfService::class, new class
        {
            public function quoteFilename(Project $project, ProjectRevision $revision, mixed $tender = null, array $areaIds = []): string
            {
                return 'quote-QDS-001-P1.pdf';
            }

            public function quoteBuilder(Project $project, ProjectRevision $revision): object
            {
                return new class
                {
                    public function inline(string $filename): self
                    {
                        return $this;
                    }

                    public function toResponse($request)
                    {
                        return response('fake quote pdf');
                    }
                };
            }

            public function quoteContent(Project $project, ProjectRevision $revision, mixed $tender = null, bool $includeCover = true, array $areaIds = [], bool $includeDatasheetLinks = true, bool $mergeAreas = false): string
            {
                return AdminProjectResourceTest::pdfFixtureContent();
            }

            public function contentFromBuilder(object $builder): string
            {
                return AdminProjectResourceTest::pdfFixtureContent();
            }
        });

        Http::fake(function (Request $request) {
            if ($request->url() === 'https://tamlite.co.uk/ci_index.php/download_schedule') {
                return Http::response('{"complete":true,"message":"Processing completed!","filename":"quote-datasheets.pdf"}');
            }

            if ($request->url() === 'https://tamlite.co.uk/pdfmerge/quote-datasheets.pdf') {
                return Http::response(self::pdfFixtureContent(), 200, [
                    'Content-Type' => 'application/pdf',
                ]);
            }

            return Http::response([], 500);
        });

        $response = $this->get(route('projects.pdf.quote', [
            'project' => $project,
            'revision' => $project->active_revision_id,
            'include_datasheets' => true,
            'include_legal_page' => true,
        ]));

        $response
            ->assertOk()
            ->assertDownload('quote-QDS-001-P1-with-datasheets.pdf');

        $this->assertPdfPageCount($response->baseResponse->getFile()->getPathname(), 2);
        File::delete($response->baseResponse->getFile()->getPathname());

        $response = $this->get(route('projects.pdf.quote', [
            'project' => $project,
            'revision' => $project->active_revision_id,
            'include_datasheets' => true,
            'include_legal_page' => false,
            'merge_areas' => true,
        ]));

        $response
            ->assertOk()
            ->assertDownload('quote-QDS-001-P1-with-datasheets.pdf');

        $this->assertPdfPageCount($response->baseResponse->getFile()->getPathname(), 2);
        File::delete($response->baseResponse->getFile()->getPathname());

        $latestQuoteLog = ActivityLog::query()
            ->where('project_id', $project->id)
            ->where('action_type', 'quote_pdf.generated')
            ->latest('id')
            ->firstOrFail();

        $this->assertFalse($latestQuoteLog->payload['include_legal_page']);
        $this->assertTrue($latestQuoteLog->payload['merge_areas']);

        $historyRows = Livewire::test(OutputProject::class, ['record' => $project->id])
            ->instance()
            ->outputHistoryRows();

        $this->assertStringContainsString('include_legal_page=0', $historyRows[0]['regenerate_url']);
        $this->assertStringContainsString('merge_areas=1', $historyRows[0]['regenerate_url']);

        $this->assertSame(ProjectStatus::Quoted, $project->fresh()->status);
    }

    public function test_authorized_user_can_request_quote_approval(): void
    {
        $admin = User::factory()->admin()->create();
        $salesUser = User::factory()->sales()->create();
        $this->actingAs($salesUser);

        $project = Project::factory()->for($salesUser)->create([
            'name' => 'Approval Request Project',
        ]);
        $project->activeRevision->update([
            'validated' => true,
            'validated_at' => now(),
            'validated_by' => $salesUser->id,
        ]);

        Livewire::test(OutputProject::class, ['record' => $project->id])
            ->assertSee('Approval Required')
            ->assertSee('Request Approval')
            ->call('requestQuoteApproval')
            ->assertSee('Approval has been requested')
            ->assertSee('Requested');

        $this->assertSame(ProjectStatus::ApprovalRequested, $project->fresh()->status);
        $this->assertDatabaseHas(ActivityLog::class, [
            'project_id' => $project->id,
            'action_type' => 'quote_approval.requested',
            'revision_number' => 1,
        ]);

        $this->actingAs($admin);

        Livewire::test(ListActivityLogs::class)
            ->assertSee('Requested quote approval')
            ->assertSee('P1');
    }

    public function test_any_output_user_can_request_quote_approval_without_validation(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = Project::factory()->for($user)->create();

        Livewire::test(OutputProject::class, ['record' => $project->id])
            ->assertSee('Approval Required')
            ->assertSee('Request Approval')
            ->assertDontSee('View Validation')
            ->assertDontSee('Validation must pass before outputs can be generated.')
            ->call('requestQuoteApproval')
            ->assertSee('Requested');

        $this->assertFalse($project->activeRevision->fresh()->validated);
        $this->assertSame(ProjectStatus::ApprovalRequested, $project->fresh()->status);
    }

    public function test_admin_can_switch_between_single_pdf_and_document_pack_tabs(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();

        $component = Livewire::test(OutputProject::class, ['record' => $project->id])
            ->assertSet('outputTab', 'single')
            ->assertSee('Quote status')
            ->assertSee('Quick Output')
            ->assertSee('Document Packs')
            ->assertSee('Quote with pricing.')
            ->assertSee('Schedule without pricing.')
            ->assertSee('About datasheets')
            ->assertDontSee('Learn more')
            ->assertDontSee('Build a reusable pack, drag documents into the required order');

        $this->assertLessThan(
            strpos($component->html(), 'role="tablist"'),
            strpos($component->html(), 'Quote status'),
        );

        $component
            ->set('outputTab', 'packs')
            ->assertSee('Quote status')
            ->assertSee('Build a reusable pack, drag documents into the required order')
            ->assertDontSee('Quote with pricing.')
            ->assertDontSee('Schedule without pricing.');
    }

    public function test_admin_can_export_the_active_revision_as_csv_with_prices(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'reference_number' => 'CSV-001',
            'name' => 'CSV Project',
        ]);
        $area = $project->activeRevision->areas()->first();
        $area->lines()->create([
            'code' => 'CSV-SKU',
            'ref' => 'A1',
            'description' => 'CSV product',
            'qty' => 3,
            'type' => ProjectLineType::Standard->value,
            'unit_price' => 12.50,
            'notes' => 'CSV notes',
            'status' => 'Approved',
            'sort_order' => 0,
        ]);
        $project->activeRevision->update([
            'validated' => true,
            'validated_at' => now(),
            'validated_by' => $admin->id,
        ]);

        $response = $this->get(route('projects.export.csv', [
            'project' => $project,
            'revision' => $project->active_revision_id,
        ]));

        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $response->assertDownload('CSV-001-CSVProject-TL-LS-P01.csv');

        $csv = $response->streamedContent();

        $this->assertStringContainsString('Area,Ref,Qty,Code,Description,Type,"Unit Price","Line Total",Notes,Status', $csv);
        $this->assertStringContainsString(',A1,3,CSV-SKU,"CSV product",', $csv);
        $this->assertStringContainsString('CSV-SKU', $csv);
        $this->assertStringContainsString('12.50', $csv);
        $this->assertStringContainsString('37.50', $csv);
    }

    public function test_admin_can_export_the_active_revision_as_csv_without_prices_in_pdf_column_order(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'reference_number' => 'CSV-002',
        ]);
        $area = $project->activeRevision->areas()->first();
        $area->lines()->create([
            'code' => 'CSV-SKU',
            'ref' => 'A1',
            'description' => 'CSV product',
            'qty' => 3,
            'type' => ProjectLineType::Standard->value,
            'unit_price' => 12.50,
            'notes' => 'CSV notes',
            'status' => 'Approved',
            'sort_order' => 0,
        ]);

        $response = $this->get(route('projects.export.unpriced-csv', [
            'project' => $project,
            'revision' => $project->active_revision_id,
        ]));

        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $csv = $response->streamedContent();

        $this->assertStringContainsString('Area,Ref,Qty,Code,Description,Type,Notes,Status', $csv);
        $this->assertStringContainsString(',A1,3,CSV-SKU,"CSV product",', $csv);
        $this->assertStringNotContainsString('Unit Price', $csv);
        $this->assertStringNotContainsString('12.50', $csv);
    }

    public function test_quote_pdf_can_be_generated_for_the_active_revision(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'reference_number' => 'QUOTE-REF',
        ]);
        $revision = $project->activeRevision;
        $revision->update([
            'validated' => true,
            'validated_at' => now(),
            'validated_by' => $admin->id,
            'status' => ProjectRevisionStatus::Approved,
        ]);

        $this->instance(ProjectSchedulePdfService::class, new class
        {
            public function quoteFilename(Project $project, ProjectRevision $revision, mixed $tender = null, array $areaIds = []): string
            {
                return 'quote-QUOTE-REF-P1.pdf';
            }

            public function quoteBuilder(Project $project, ProjectRevision $revision): object
            {
                return new class
                {
                    public function inline(string $filename): self
                    {
                        return $this;
                    }

                    public function toResponse($request)
                    {
                        return response('fake quote pdf');
                    }
                };
            }

            public function quoteContent(Project $project, ProjectRevision $revision, mixed $tender = null, bool $includeCover = true, array $areaIds = [], bool $includeDatasheetLinks = true, bool $mergeAreas = false): string
            {
                return AdminProjectResourceTest::pdfFixtureContent();
            }

            public function contentFromBuilder(object $builder): string
            {
                return AdminProjectResourceTest::pdfFixtureContent();
            }
        });

        $response = $this->get(route('projects.pdf.quote', [
            'project' => $project,
            'revision' => $revision->id,
        ]));

        $response
            ->assertOk()
            ->assertDownload('quote-QUOTE-REF-P1.pdf');

        $this->assertPdfPageCount($response->baseResponse->getFile()->getPathname(), 1);
        File::delete($response->baseResponse->getFile()->getPathname());

        $this->assertSame(ProjectStatus::Quoted, $project->fresh()->status);
    }

    public function test_priced_quote_template_displays_totals(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Quote User']);
        $project = Project::factory()->for($admin)->create([
            'name' => 'Quote Totals Project',
            'reference_number' => 'QT-001',
            'customer_name' => 'Example Customer',
            'contractor' => 'This Must Not Appear',
            'site_location' => 'Telford, Shropshire',
        ]);
        $revision = $project->activeRevision;
        $area = $revision->areas()->first();
        $area->lines()->createMany([
            [
                'code' => 'QUOTE-1',
                'description' => 'First quote line',
                'qty' => 4,
                'type' => ProjectLineType::Standard->value,
                'unit_price' => 11.25,
                'sort_order' => 0,
            ],
            [
                'code' => 'QUOTE-2',
                'description' => 'Second quote line',
                'qty' => 2,
                'type' => ProjectLineType::Standard->value,
                'unit_price' => 20.00,
                'sort_order' => 1,
            ],
        ]);

        $areas = ProjectArea::where('project_revision_id', $revision->id)
            ->with('lines')
            ->orderBy('sort_order')
            ->get();

        $html = view('pdfs.schedule', [
            'project' => $project->load('user'),
            'revision' => $revision,
            'areas' => $areas,
            'documentTitle' => 'Lighting Quote',
            'showPrices' => true,
        ])->render();

        $this->assertStringContainsString('Total:', $html);
        $this->assertStringContainsString('£85.00', $html);
        $this->assertStringContainsString('<span>Total Quantity <strong>6</strong></span>', $html);
        $this->assertStringContainsString('<span>Total Lines <strong>2</strong></span>', $html);
        $this->assertLessThan(strpos($html, '<span>Total Quantity'), strpos($html, '<span>Total Lines'));
        $this->assertStringContainsString('Lines', $html);
        $this->assertStringContainsString('2 Lines', $html);
        $this->assertStringContainsString('Qty 6', $html);
        $this->assertLessThan(strpos($html, '<div class="area-block">'), strpos($html, '<div class="output-summary">'));
        $this->assertGreaterThan(strrpos($html, '<div class="area-block">'), strpos($html, '<div class="quote-summary">'));
        $this->assertLessThan(strrpos($html, 'class="legal-blurb-row"'), strpos($html, '<td class="label">Total:</td>'));
        $this->assertGreaterThan(strpos($html, 'class="final-line-and-legal"'), strpos($html, '<td class="label">Total:</td>'));

        $scheduleHtml = app(ProjectSchedulePdfService::class)->builder($project, $revision)->getHtml();
        $this->assertStringContainsString('<span>Total Quantity <strong>6</strong></span>', $scheduleHtml);
        $this->assertStringContainsString('<span>Total Lines <strong>2</strong></span>', $scheduleHtml);
        $this->assertLessThan(strpos($scheduleHtml, '<span>Total Quantity'), strpos($scheduleHtml, '<span>Total Lines'));
        $this->assertStringNotContainsString('<td class="label">Total:</td>', $scheduleHtml);
    }

    public function test_p1_schedule_and_quote_show_revision_and_hide_contractor_metadata(): void
    {
        $user = User::factory()->create(['name' => 'PDF User']);
        $project = Project::factory()->for($user)->create([
            'contractor' => 'Hidden Contractor',
            'site_location' => 'Visible Project Location',
            'branch_name' => 'Birmingham Central',
        ]);
        $revision = $project->activeRevision;
        $areas = $revision->areas()->with('lines')->get();

        foreach ([
            ['title' => 'Lighting Schedule', 'showPrices' => false],
            ['title' => 'Lighting Quote', 'showPrices' => true],
        ] as $document) {
            $html = view('pdfs.schedule', [
                'project' => $project->load('user'),
                'revision' => $revision,
                'areas' => $areas,
                'documentTitle' => $document['title'],
                'showPrices' => $document['showPrices'],
            ])->render();

            $this->assertStringContainsString('Rev: </span><span class="ref-val">P1</span>', $html);
            $this->assertStringContainsString('Revision:</span> P1', $html);
            $this->assertStringNotContainsString('Contractor:', $html);
            $this->assertStringNotContainsString('Hidden Contractor', $html);
            $this->assertStringContainsString('Project Location:', $html);
            $this->assertStringContainsString('Visible Project Location', $html);
            $this->assertMatchesRegularExpression(
                '/<div class="project-meta-row">\s*<span class="meta-lbl">Project Location:<\/span> Visible Project Location.*?<span class="meta-lbl">Branch:<\/span> Birmingham Central\s*<\/div>/s',
                $html,
            );
        }

        $project->update([
            'site_location' => null,
            'branch_name' => null,
        ]);

        foreach ([
            ['title' => 'Lighting Schedule', 'showPrices' => false],
            ['title' => 'Lighting Quote', 'showPrices' => true],
        ] as $document) {
            $html = view('pdfs.schedule', [
                'project' => $project->fresh(['user']),
                'revision' => $revision,
                'areas' => $areas,
                'documentTitle' => $document['title'],
                'showPrices' => $document['showPrices'],
            ])->render();

            $this->assertStringNotContainsString('Project Location:', $html);
            $this->assertStringNotContainsString('Branch:', $html);
        }
    }

    public function test_pdf_pagination_keeps_the_final_product_total_and_legal_notes_together(): void
    {
        $chrome = new Process(['node', '--input-type=module', '-e', 'import puppeteer from "puppeteer"; process.stdout.write(await puppeteer.executablePath({headless:"shell"}));']);
        $chrome->mustRun();
        config(['laravel-pdf.browsershot.chrome_path' => trim($chrome->getOutput())]);

        $project = Project::factory()->create();
        $revision = $project->activeRevision;
        $area = $revision->areas()->firstOrFail();
        $directory = storage_path('app/private/pdf-pagination-'.uniqid());
        File::ensureDirectoryExists($directory);

        try {
            foreach ([18, 28, 40] as $lineCount) {
                $area->lines()->delete();

                for ($index = 1; $index <= $lineCount; $index++) {
                    $area->lines()->create([
                        'code' => $index === $lineCount ? 'FINAL-PRODUCT' : 'PRODUCT-'.$index,
                        'description' => 'Lighting product with a description for pagination testing',
                        'qty' => 1,
                        'unit_price' => 10,
                        'sort_order' => $index,
                    ]);
                }

                $area->lines()->create(['code' => null, 'sort_order' => $lineCount + 1]);

                foreach (['schedule', 'quote'] as $documentType) {
                    $caseDirectory = $directory.'/'.$documentType.'-'.$lineCount;
                    File::ensureDirectoryExists($caseDirectory);
                    $pdfPath = $caseDirectory.'/output.pdf';
                    app(ProjectSchedulePdfService::class)->builder($project, $revision, $documentType)->save($pdfPath);
                    $text = new Process(['gs', '-q', '-dBATCH', '-dNOPAUSE', '-sDEVICE=txtwrite', '-sOutputFile='.$caseDirectory.'/page-%d.txt', $pdfPath]);
                    $text->mustRun();
                    $pages = File::glob($caseDirectory.'/page-*.txt');
                    $this->assertNotEmpty($pages);
                    $foundFinalProduct = false;

                    foreach ($pages as $page) {
                        $content = preg_replace('/\s+/', ' ', File::get($page));
                        $this->assertStringContainsString('Tamlite Lighting', $content);
                        $this->assertStringContainsString('projects@tamlite.co.uk', $content);
                        $this->assertStringNotContainsString('Tamlite Technical', $content);
                        $this->assertStringNotContainsString('technical@tamlite.co.uk', $content);
                        $this->assertStringNotContainsString('Generated on:', $content);

                        if (str_contains($content, 'FINAL-PRODUCT')) {
                            $foundFinalProduct = true;
                            $this->assertStringContainsString('NOTE: ALL QUANTITIES', $content);
                            $this->assertStringContainsString('professional on-site commissioning', $content);

                            if ($documentType === 'quote') {
                                $this->assertStringContainsString('Total:', $content);
                                $this->assertLessThan(strpos($content, 'NOTE: ALL QUANTITIES'), strpos($content, 'Total:'));
                            }
                        } elseif (str_contains($content, 'NOTE: ALL QUANTITIES') || str_contains($content, 'Total:') || str_contains($content, 'professional on-site commissioning')) {
                            $this->fail('The total or legal notes were separated from the final product in '.$documentType.' with '.$lineCount.' lines.');
                        }
                    }

                    $this->assertTrue($foundFinalProduct);
                }
            }
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_schedule_legal_blurb_is_grouped_with_final_line_item_table(): void
    {
        $user = User::factory()->create(['name' => 'PDF User']);
        $project = Project::factory()->for($user)->create();
        $revision = $project->activeRevision;
        $area = $revision->areas()->firstOrFail();

        ProjectLine::create([
            'project_area_id' => $area->id,
            'code' => 'AST110NWD',
            'description' => 'ASTRO 10W - 4000K',
            'qty' => 32,
            'type' => ProjectLineType::Standard,
            'sort_order' => 0,
        ]);

        ProjectLine::create([
            'project_area_id' => $area->id,
            'code' => 'AST220NWM3',
            'description' => 'ASTRO 20W - 4000K',
            'qty' => 3,
            'type' => ProjectLineType::Standard,
            'sort_order' => 1,
        ]);

        $html = view('pdfs.schedule', [
            'project' => $project->load('user'),
            'revision' => $revision,
            'areas' => ProjectArea::where('project_revision_id', $revision->id)->with('lines')->get(),
            'documentTitle' => 'Lighting Schedule',
            'showPrices' => false,
        ])->render();

        $this->assertStringContainsString('class="final-line-and-legal"', $html);
        $this->assertStringContainsString('class="legal-blurb-row"', $html);
        $this->assertLessThan(
            strpos($html, 'class="legal-blurb-row"'),
            strpos($html, 'AST220NWM3'),
        );
    }

    public function test_admin_can_paste_products_with_optional_description_and_price_columns(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $area = $project->activeRevision->areas()->first();
        $twoColumnProduct = Product::factory()->create([
            'sku' => 'TWO-COL',
            'product_name' => 'Two Column Product',
            'description' => 'Two Column Product Description',
            'price' => 12.34,
        ]);
        $threeColumnProduct = Product::factory()->create([
            'sku' => 'THREE-COL',
            'product_name' => 'Three Column Product',
            'description' => 'Three Column Product Description',
            'price' => 56.78,
        ]);
        $fourColumnProduct = Product::factory()->create([
            'sku' => 'FOUR-COL',
            'product_name' => 'Four Column Product',
            'description' => 'Four Column Product Description',
            'price' => 90.12,
        ]);
        $fiveColumnProduct = Product::factory()->create([
            'sku' => 'FIVE-COL',
            'product_name' => 'Five Column Product',
            'description' => 'Five Column Product Description',
            'price' => 10.00,
        ]);
        $sixColumnProduct = Product::factory()->create([
            'sku' => 'SIX-COL',
            'product_name' => 'Six Column Product',
            'description' => 'Six Column Product Description',
            'price' => 20.00,
        ]);
        $sevenColumnProduct = Product::factory()->create([
            'sku' => 'SEVEN-COL',
            'product_name' => 'Seven Column Product',
            'description' => 'Seven Column Product Description',
            'price' => 30.00,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('openPasteProductsModal', $area->id)
            ->set('pastedProductData', implode("\n", [
                "1\tTWO-COL",
                "2\tTHREE-COL\tDiscarded description",
                "3\tFOUR-COL\tDiscarded description\t44.44",
                "4\tFIVE-COL\tDiscarded description\t55.55\t10%",
                "5\tSIX-COL\tDiscarded description\t66.66\t20%\t11.11",
                "6\tSEVEN-COL\tDiscarded description\t77.77\t30%\t22.22\t133.32",
            ]))
            ->call('addPastedProducts')
            ->assertSet('pasteProductsModalOpen', false)
            ->assertSet('pasteProductsError', null);

        $lines = $area->lines()->orderBy('sort_order')->get();

        $this->assertCount(6, $lines);

        $this->assertSame($twoColumnProduct->id, $lines[0]->product_id);
        $this->assertSame('TWO-COL', $lines[0]->code);
        $this->assertSame('Two Column Product Description', $lines[0]->description);
        $this->assertSame(1, $lines[0]->qty);
        $this->assertSame('12.34', $lines[0]->unit_price);

        $this->assertSame($threeColumnProduct->id, $lines[1]->product_id);
        $this->assertSame('THREE-COL', $lines[1]->code);
        $this->assertSame('Three Column Product Description', $lines[1]->description);
        $this->assertSame(2, $lines[1]->qty);
        $this->assertSame('56.78', $lines[1]->unit_price);

        $this->assertSame($fourColumnProduct->id, $lines[2]->product_id);
        $this->assertSame('FOUR-COL', $lines[2]->code);
        $this->assertSame('Four Column Product Description', $lines[2]->description);
        $this->assertSame(3, $lines[2]->qty);
        $this->assertSame('44.44', $lines[2]->unit_price);

        $this->assertSame($fiveColumnProduct->id, $lines[3]->product_id);
        $this->assertSame('FIVE-COL', $lines[3]->code);
        $this->assertSame('Five Column Product Description', $lines[3]->description);
        $this->assertSame(4, $lines[3]->qty);
        $this->assertSame('55.55', $lines[3]->unit_price);

        $this->assertSame($sixColumnProduct->id, $lines[4]->product_id);
        $this->assertSame('SIX-COL', $lines[4]->code);
        $this->assertSame('Six Column Product Description', $lines[4]->description);
        $this->assertSame(5, $lines[4]->qty);
        $this->assertSame('11.11', $lines[4]->unit_price);

        $this->assertSame($sevenColumnProduct->id, $lines[5]->product_id);
        $this->assertSame('SEVEN-COL', $lines[5]->code);
        $this->assertSame('Seven Column Product Description', $lines[5]->description);
        $this->assertSame(6, $lines[5]->qty);
        $this->assertSame('22.22', $lines[5]->unit_price);
    }

    public function test_paste_products_rejects_single_column_rows(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $area = $project->activeRevision->areas()->first();

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('openPasteProductsModal', $area->id)
            ->set('pastedProductData', 'ONLY-QTY')
            ->call('addPastedProducts')
            ->assertSet('pasteProductsModalOpen', true)
            ->assertSet('pasteProductsError', '1 pasted row could not be imported. Check that each row has Qty and SKU columns.')
            ->assertSee('1 pasted row could not be imported.');

        $this->assertSame(0, $area->lines()->count());
    }

    public function test_paste_products_warns_when_no_rows_can_be_imported(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $area = $project->activeRevision->areas()->first();

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('openPasteProductsModal', $area->id)
            ->set('pastedProductData', "not-a-qty\t\tDescription\tfree\n\tNO-QTY\tDescription\t12.00")
            ->call('addPastedProducts')
            ->assertSet('pasteProductsModalOpen', true)
            ->assertSet('pasteProductsError', '2 pasted rows could not be imported. Check that each row has Qty and SKU columns.')
            ->assertSee('2 pasted rows could not be imported.');

        $this->assertSame(0, $area->lines()->count());
    }

    public function test_paste_products_warns_when_some_rows_are_skipped(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $area = $project->activeRevision->areas()->first();
        $product = Product::factory()->create([
            'sku' => 'VALID-SKU',
            'product_name' => 'Valid Product',
            'description' => 'Valid Product Description',
            'price' => 99.99,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('openPasteProductsModal', $area->id)
            ->assertSet('pasteProductsError', null)
            ->set('pastedProductData', "bad\tBROKEN\tDescription\t12.00\n2\tVALID-SKU\tDescription\t14.50\n3\tNO-PRICE\tDescription\tfree")
            ->call('addPastedProducts')
            ->assertSet('pasteProductsModalOpen', false)
            ->assertSet('pasteProductsError', null)
            ->assertNotified('Some products were not added');

        $line = $area->lines()->first();

        $this->assertSame($product->id, $line->product_id);
        $this->assertSame('VALID-SKU', $line->code);
        $this->assertSame(2, $line->qty);
        $this->assertSame('14.50', $line->unit_price);
    }

    public function test_line_fields_can_only_be_updated_in_the_viewed_revision(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $activeArea = $project->activeRevision->areas()->first();

        $activeRevisionLine = $activeArea->lines()->create([
            'code' => 'ACTIVE',
            'description' => 'Active revision line',
            'qty' => 1,
            'type' => ProjectLineType::Custom->value,
            'sort_order' => 0,
        ]);

        $secondRevision = ProjectRevision::create([
            'project_id' => $project->id,
            'revision_number' => 2,
            'created_by' => $admin->id,
        ]);

        ProjectArea::create([
            'project_id' => $project->id,
            'project_revision_id' => $secondRevision->id,
            'name' => 'Second revision area',
            'sort_order' => 0,
        ]);

        $this->assertLivewireCallFails(function () use ($project, $secondRevision, $activeRevisionLine): void {
            Livewire::test(ViewProject::class, ['record' => $project->id])
                ->set('viewingRevisionId', $secondRevision->id)
                ->call('updateLineField', $activeRevisionLine->id, 'description', 'Cross-revision edit')->assertNotFound();
        });

        $this->assertSame('Active revision line', $activeRevisionLine->fresh()->description);
    }

    public function test_free_typed_line_code_is_stored_uppercase(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $line = $project->activeRevision->areas()->first()->lines()->create([
            'description' => 'Manual line',
            'qty' => 1,
            'type' => ProjectLineType::Custom->value,
            'sort_order' => 0,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('updateLineField', $line->id, 'code', 'abc123x');

        $this->assertSame('ABC123X', $line->fresh()->code);
    }

    public function test_editing_line_code_to_known_sku_updates_product_description_and_price(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $replacementProduct = Product::factory()->create([
            'sku' => 'KNOWN-SKU',
            'product_name' => 'Known Product',
            'description' => 'Known Product Description',
            'price' => 45.67,
        ]);
        $line = $project->activeRevision->areas()->first()->lines()->create([
            'code' => 'OLD-SKU',
            'description' => 'Old description',
            'qty' => 1,
            'type' => ProjectLineType::Custom->value,
            'unit_price' => 12.34,
            'approved' => true,
            'approved_at' => now(),
            'approved_by' => $admin->id,
            'validation_flagged' => true,
            'validation_note' => 'Previous warning',
            'sort_order' => 0,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('updateLineField', $line->id, 'code', 'known-sku');

        $line->refresh();

        $this->assertSame($replacementProduct->id, $line->product_id);
        $this->assertSame('KNOWN-SKU', $line->code);
        $this->assertSame('Known Product Description', $line->description);
        $this->assertSame('45.67', $line->unit_price);
        $this->assertSame(ProjectLineType::Standard, $line->type);
        $this->assertSame('Priced', $line->status);
        $this->assertFalse($line->approved);
        $this->assertNull($line->approved_at);
        $this->assertNull($line->approved_by);
        $this->assertFalse($line->validation_flagged);
        $this->assertNull($line->validation_note);
    }

    public function test_editing_line_code_to_unknown_sku_blanks_description_and_zeroes_price(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $line = $project->activeRevision->areas()->first()->lines()->create([
            'code' => 'OLD-SKU',
            'description' => 'Old description',
            'qty' => 1,
            'type' => ProjectLineType::Standard->value,
            'unit_price' => 12.34,
            'sort_order' => 0,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('updateLineField', $line->id, 'code', 'missing-sku');

        $line->refresh();

        $this->assertNull($line->product_id);
        $this->assertSame('MISSING-SKU', $line->code);
        $this->assertSame('', $line->description);
        $this->assertSame('0.00', $line->unit_price);
        $this->assertSame(ProjectLineType::Custom, $line->type);
        $this->assertSame('Priced', $line->status);
    }

    public function test_non_pricing_user_editing_line_code_preserves_existing_price(): void
    {
        $technical = User::factory()->technical()->create();
        $this->actingAs($technical);

        $project = Project::factory()->for($technical)->create();
        $replacementProduct = Product::factory()->create([
            'sku' => 'KNOWN-SKU',
            'product_name' => 'Known Product',
            'description' => 'Known Product Description',
            'price' => 45.67,
        ]);
        $line = $project->activeRevision->areas()->first()->lines()->create([
            'code' => 'OLD-SKU',
            'description' => 'Old description',
            'qty' => 1,
            'type' => ProjectLineType::Custom->value,
            'unit_price' => 77.77,
            'approved' => true,
            'approved_at' => now(),
            'approved_by' => $technical->id,
            'sort_order' => 0,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('updateLineField', $line->id, 'code', 'known-sku');

        $line->refresh();

        $this->assertSame($replacementProduct->id, $line->product_id);
        $this->assertSame('KNOWN-SKU', $line->code);
        $this->assertSame('Known Product Description', $line->description);
        $this->assertSame('77.77', $line->unit_price);
        $this->assertFalse($line->approved);
    }

    public function test_line_fields_can_be_cleared_for_spacing_rows(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $line = $project->activeRevision->areas()->first()->lines()->create([
            'code' => 'SPACER',
            'ref' => 'A1',
            'description' => 'Spacer row',
            'qty' => 1,
            'unit_price' => 12.34,
            'notes' => 'Spacing note',
            'type' => ProjectLineType::Custom->value,
            'sort_order' => 0,
        ]);

        $component = Livewire::test(ViewProject::class, ['record' => $project->id]);

        foreach (['code', 'ref', 'description', 'qty', 'unit_price', 'notes'] as $field) {
            $component->call('updateLineField', $line->id, $field, '');
        }

        $line->refresh();

        $this->assertNull($line->code);
        $this->assertNull($line->ref);
        $this->assertSame('', $line->description);
        $this->assertNull($line->qty);
        $this->assertNull($line->unit_price);
        $this->assertNull($line->notes);
    }

    public function test_site_location_saves_for_local_and_salesforce_projects_with_a_200_character_limit(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        Http::fake();

        $location = str_repeat('é', 180)." O'Brien & Sons, UK!";
        $location .= str_repeat('x', 200 - mb_strlen($location));

        foreach ([false, true] as $isSalesforceProject) {
            $project = Project::factory()->for($admin)->create([
                'salesforce_project' => $isSalesforceProject,
                'salesforce_id' => $isSalesforceProject ? '006000000000001AAA' : null,
                'site_location' => 'Original location',
            ]);

            Livewire::test(ViewProject::class, ['record' => $project->id])
                ->callAction('editProject', ['site_location' => $location])
                ->assertHasNoActionErrors();

            $this->assertSame(trim($location), $project->fresh()->site_location);

            Livewire::test(ViewProject::class, ['record' => $project->id])
                ->callAction('editProject', ['site_location' => str_repeat('é', 201)])
                ->assertHasActionErrors(['site_location' => 'max']);

            $this->assertSame(trim($location), $project->fresh()->site_location);

            Livewire::test(ViewProject::class, ['record' => $project->id])
                ->callAction('editProject', ['site_location' => null])
                ->assertHasNoActionErrors();

            $this->assertNull($project->fresh()->site_location);
        }
    }

    public function test_salesforce_project_details_save_does_not_upload_pdf_without_products(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Empty Salesforce Project',
            'customer_name' => 'Example Customer',
            'reference_number' => '22600',
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
        ]);

        Http::fake();

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->callAction('editProject', [
                'name' => 'Empty Salesforce Project Updated',
                'reference_number' => '22600',
                'customer_name' => 'Example Customer',
                'contractor' => null,
                'site_location' => null,
                'owner_email' => $project->owner_email,
                'created_by_email' => $project->created_by_email,
                'department' => null,
                'date' => $project->date->format('Y-m-d'),
                'revision' => $project->revision,
                'visibility' => $project->visibility->value,
                'branch_name' => null,
                'cover_percentage' => null,
                'quote_notes' => null,
                'internal_notes' => null,
                'general_notes' => null,
            ]);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/sobjects/ContentVersion'));
        $this->assertSame('Empty Salesforce Project Updated', $project->fresh()->name);
        $this->assertDatabaseHas('activity_logs', [
            'project_id' => $project->id,
            'action_type' => 'project.details_saved',
        ]);
    }

    public function test_salesforce_project_details_save_updates_amount_when_value_changes(): void
    {
        config(['services.salesforce.url' => 'https://example.my.salesforce.com']);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Salesforce Project',
            'customer_name' => 'Example Customer',
            'reference_number' => '22600',
            'salesforce_project' => true,
            'salesforce_id' => '006000000000001AAA',
            'value' => 100,
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/services/oauth2/token')) {
                return Http::response([
                    'access_token' => 'test-token',
                    'instance_url' => 'https://example.my.salesforce.com',
                ]);
            }

            if ($request->method() === 'PATCH' && str_contains($request->url(), '/services/data/v65.0/sobjects/Opportunity/006000000000001AAA')) {
                return Http::response([], 204);
            }

            return Http::response([], 500);
        });

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->callAction('editProject', [
                'name' => 'Salesforce Project Updated',
                'reference_number' => '22600',
                'customer_name' => 'Example Customer',
                'contractor' => null,
                'site_location' => null,
                'owner_email' => $project->owner_email,
                'created_by_email' => $project->created_by_email,
                'department' => null,
                'date' => $project->date->format('Y-m-d'),
                'revision' => $project->revision,
                'visibility' => $project->visibility->value,
                'branch_name' => null,
                'cover_percentage' => null,
                'value' => 150,
                'quote_notes' => null,
                'internal_notes' => null,
                'general_notes' => null,
            ]);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && str_contains($request->url(), '/services/data/v65.0/sobjects/Opportunity/006000000000001AAA')
            && $request->data()['Amount'] === 150.0);

        $this->assertDatabaseHas('activity_logs', [
            'project_id' => $project->id,
            'action_type' => 'project.details_saved',
        ]);
    }

    public function test_lines_cannot_be_sorted_into_an_area_from_another_project(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $otherProject = Project::factory()->for($admin)->create();

        $line = $project->activeRevision->areas()->first()->lines()->create([
            'code' => 'SOURCE',
            'description' => 'Source line',
            'qty' => 1,
            'type' => ProjectLineType::Custom->value,
            'sort_order' => 0,
        ]);

        $otherProjectArea = $otherProject->activeRevision->areas()->first();

        $this->assertLivewireCallFails(function () use ($project, $line, $otherProjectArea): void {
            Livewire::test(ViewProject::class, ['record' => $project->id])
                ->call('sortLine', $line->id, 0, $otherProjectArea->id)->assertNotFound();
        });

        $this->assertSame($line->project_area_id, $line->fresh()->project_area_id);
    }

    public function test_lines_can_only_be_duplicated_in_the_viewed_revision(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $activeArea = $project->activeRevision->areas()->first();

        $activeRevisionLine = $activeArea->lines()->create([
            'code' => 'DUP',
            'description' => 'Do not duplicate',
            'qty' => 1,
            'type' => ProjectLineType::Custom->value,
            'sort_order' => 0,
        ]);

        $secondRevision = ProjectRevision::create([
            'project_id' => $project->id,
            'revision_number' => 2,
            'created_by' => $admin->id,
        ]);

        ProjectArea::create([
            'project_id' => $project->id,
            'project_revision_id' => $secondRevision->id,
            'name' => 'Second revision area',
            'sort_order' => 0,
        ]);

        $this->assertLivewireCallFails(function () use ($project, $secondRevision, $activeRevisionLine): void {
            Livewire::test(ViewProject::class, ['record' => $project->id])
                ->set('viewingRevisionId', $secondRevision->id)
                ->call('duplicateLine', $activeRevisionLine->id)->assertNotFound();
        });

        $this->assertSame(1, $activeArea->lines()->count());
    }

    public function test_lines_can_only_be_deleted_in_the_viewed_revision(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $activeArea = $project->activeRevision->areas()->first();

        $activeRevisionLine = $activeArea->lines()->create([
            'code' => 'KEEP',
            'description' => 'Keep me',
            'qty' => 1,
            'type' => ProjectLineType::Custom->value,
            'sort_order' => 0,
        ]);

        $secondRevision = ProjectRevision::create([
            'project_id' => $project->id,
            'revision_number' => 2,
            'created_by' => $admin->id,
        ]);

        ProjectArea::create([
            'project_id' => $project->id,
            'project_revision_id' => $secondRevision->id,
            'name' => 'Second revision area',
            'sort_order' => 0,
        ]);

        $this->assertLivewireCallFails(function () use ($project, $secondRevision, $activeRevisionLine): void {
            Livewire::test(ViewProject::class, ['record' => $project->id])
                ->set('viewingRevisionId', $secondRevision->id)
                ->call('deleteLine', $activeRevisionLine->id)->assertNotFound();
        });

        $this->assertDatabaseHas('project_lines', ['id' => $activeRevisionLine->id]);
    }

    public function test_lines_can_be_sorted_between_areas_in_the_viewed_revision(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $sourceArea = $project->activeRevision->areas()->first();
        $targetArea = ProjectArea::create([
            'project_id' => $project->id,
            'project_revision_id' => $project->active_revision_id,
            'name' => 'First Floor',
            'sort_order' => 1,
        ]);

        $line = $sourceArea->lines()->create([
            'code' => 'MOVE',
            'description' => 'Move me',
            'qty' => 1,
            'type' => ProjectLineType::Custom->value,
            'sort_order' => 0,
        ]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('sortLine', $line->id, 0, $targetArea->id);

        $this->assertSame($targetArea->id, $line->fresh()->project_area_id);
    }

    public function test_activity_logs_snapshot_the_project_revision_number(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('createNewRevision');

        $revisionLog = ActivityLog::where('project_id', $project->id)
            ->where('action_type', 'revision.created')
            ->first();

        $this->assertSame(2, $revisionLog?->revision_number);
    }

    public function test_activity_logs_table_shows_the_revision_number(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'reference_number' => 'REF-003',
            'revision' => 3,
        ]);

        ActivityLog::create([
            'user_id' => $admin->id,
            'project_id' => $project->id,
            'action_type' => 'project.updated',
            'user_email_snapshot' => $admin->email,
            'project_name_snapshot' => $project->name,
            'payload' => null,
        ]);

        Livewire::test(ListActivityLogs::class)
            ->assertSee('REF-003')
            ->assertSee('P3');
    }

    public function test_activity_logs_table_formats_changed_values_for_readability(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'reference_number' => 'REF-004',
            'revision' => 1,
        ]);

        ActivityLog::create([
            'user_id' => $admin->id,
            'project_id' => $project->id,
            'action_type' => 'project.updated',
            'user_email_snapshot' => $admin->email,
            'project_name_snapshot' => $project->name,
            'payload' => [
                'status' => [
                    'old' => 'in_progress',
                    'new' => 'approval_requested',
                ],
            ],
        ]);

        Livewire::test(ListActivityLogs::class)
            ->assertSee('Changed')
            ->assertSee('Status')
            ->assertSee('In Progress')
            ->assertSee('Approval Requested')
            ->assertDontSee('in_progress')
            ->assertDontSee('approval_requested');
    }

    public function test_activity_logs_preserve_sku_formatting_and_hide_empty_to_zero_price_changes(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'reference_number' => 'REF-SKU-LOG',
        ]);

        ActivityLog::create([
            'user_id' => $admin->id,
            'project_id' => $project->id,
            'action_type' => 'line.updated',
            'user_email_snapshot' => $admin->email,
            'project_name_snapshot' => $project->name,
            'payload' => [
                'code' => 'XCLS547CTWD',
                'changes' => [
                    'code' => [
                        'old' => 'XCLS547CTWD',
                        'new' => 'XCLS547CTBD',
                    ],
                    'unit_price' => [
                        'old' => null,
                        'new' => '0.00',
                    ],
                ],
            ],
        ]);

        Livewire::test(ListActivityLogs::class)
            ->assertSee('XCLS547CTWD')
            ->assertSee('XCLS547CTBD')
            ->assertDontSee('X C L S547 C T W D')
            ->assertDontSee('X C L S547 C T B D')
            ->assertDontSee('Unit Price')
            ->assertDontSee('0.00');
    }

    public function test_empty_to_zero_unit_price_change_does_not_create_a_line_update_log(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create();
        $line = $project->activeRevision->areas()->firstOrFail()->lines()->create([
            'code' => 'ZERO-PRICE-SKU',
            'description' => 'Zero price logging test',
            'qty' => 1,
            'unit_price' => null,
            'sort_order' => 1,
        ]);

        $this->travel(6)->minutes();

        $line->update(['unit_price' => 0]);

        $this->assertDatabaseMissing('activity_logs', [
            'project_id' => $project->id,
            'action_type' => 'line.updated',
        ]);
        $this->assertSame('0.00', $line->fresh()->unit_price);
    }

    public function test_activity_logs_table_hides_note_contents_for_line_updates(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'reference_number' => 'REF-005',
            'revision' => 1,
        ]);

        ActivityLog::create([
            'user_id' => $admin->id,
            'project_id' => $project->id,
            'action_type' => 'line.updated',
            'user_email_snapshot' => $admin->email,
            'project_name_snapshot' => $project->name,
            'payload' => [
                'code' => 'SKU-001',
                'changes' => [
                    'validation_note' => [
                        'old' => 'Approved: SKU "SKU-001" has no product RRP. Review the quote price before approving.',
                        'new' => '',
                    ],
                    'notes' => [
                        'old' => '',
                        'new' => 'Long private project note that should not be displayed in the log table.',
                    ],
                ],
            ],
        ]);

        Livewire::test(ListActivityLogs::class)
            ->assertSee('SKU-001')
            ->assertSee('Cleared')
            ->assertSee('Validation Note')
            ->assertSee('Added')
            ->assertSee('Notes')
            ->assertDontSee('Review the quote price before approving')
            ->assertDontSee('Long private project note');
    }

    public function test_activity_logs_table_shows_project_name_fallback_when_reference_is_missing(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Local Project Without Reference',
            'reference_number' => null,
            'revision' => 2,
        ]);

        ActivityLog::create([
            'user_id' => $admin->id,
            'project_id' => $project->id,
            'action_type' => 'project.updated',
            'user_email_snapshot' => $admin->email,
            'project_name_snapshot' => $project->name,
            'payload' => null,
        ]);

        Livewire::test(ListActivityLogs::class)
            ->assertSee('Local Projec...')
            ->assertSee('P2')
            ->assertDontSee('No project');
    }

    public function test_project_history_only_shows_activity_for_the_current_project(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Visible Project',
            'reference_number' => 'VISIBLE-REF',
            'visibility' => ProjectVisibility::Private,
            'revision' => 3,
        ]);
        $otherProject = Project::factory()->for($admin)->create([
            'name' => 'Hidden Project',
            'reference_number' => 'HIDDEN-REF',
            'revision' => 9,
        ]);

        ActivityLog::create([
            'user_id' => $admin->id,
            'project_id' => $project->id,
            'action_type' => 'project.updated',
            'user_email_snapshot' => $admin->email,
            'project_name_snapshot' => $project->name,
            'payload' => [
                'customer_name' => [
                    'old' => 'Old Customer',
                    'new' => 'New Customer',
                ],
            ],
        ]);

        ActivityLog::create([
            'user_id' => $admin->id,
            'project_id' => $otherProject->id,
            'action_type' => 'project.updated',
            'user_email_snapshot' => $admin->email,
            'project_name_snapshot' => $otherProject->name,
            'payload' => [
                'customer_name' => [
                    'old' => 'Other Old Customer',
                    'new' => 'Other New Customer',
                ],
            ],
        ]);

        Livewire::test(ProjectHistory::class, ['record' => $project->id])
            ->assertSee('Visible Project')
            ->assertSee('Private')
            ->assertSee('VISIBLE-REF')
            ->assertSee('P3')
            ->assertSee('New Customer')
            ->assertDontSee('Hidden Project')
            ->assertDontSee('HIDDEN-REF')
            ->assertDontSee('P9')
            ->assertDontSee('Other New Customer');

        Livewire::test(ListActivityLogs::class)
            ->assertSee('VISIBLE-REF')
            ->assertSee('HIDDEN-REF');
    }

    public function test_activity_log_action_text_is_searchable_and_filterable(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $project = Project::factory()->for($admin)->create([
            'name' => 'Searchable Project',
            'reference_number' => 'SEARCH-REF',
            'revision' => 2,
        ]);
        $otherProject = Project::factory()->for($admin)->create([
            'name' => 'Other Project',
            'reference_number' => 'OTHER-REF',
        ]);

        ActivityLog::create([
            'user_id' => $admin->id,
            'project_id' => $project->id,
            'action_type' => 'project.updated',
            'user_email_snapshot' => $admin->email,
            'project_name_snapshot' => $project->name,
            'payload' => [
                'customer_name' => [
                    'old' => 'Old Customer',
                    'new' => 'Visible Search Text',
                ],
            ],
        ]);

        ActivityLog::create([
            'user_id' => $admin->id,
            'project_id' => $project->id,
            'action_type' => 'revision.approved',
            'user_email_snapshot' => $admin->email,
            'project_name_snapshot' => $project->name,
            'payload' => ['revision_label' => 'P2'],
        ]);

        ActivityLog::create([
            'user_id' => $admin->id,
            'project_id' => $otherProject->id,
            'action_type' => 'project.updated',
            'user_email_snapshot' => $admin->email,
            'project_name_snapshot' => $otherProject->name,
            'payload' => [
                'customer_name' => [
                    'old' => 'Other Old Customer',
                    'new' => 'Hidden Search Text',
                ],
            ],
        ]);

        Livewire::test(ListActivityLogs::class)
            ->searchTable('Visible Search Text')
            ->assertSee('Visible Search Text')
            ->assertDontSee('Hidden Search Text');

        Livewire::test(ListActivityLogs::class)
            ->searchTable('Approved and locked')
            ->assertSee('Approved and locked')
            ->assertDontSee('Visible Search Text');

        Livewire::test(ProjectHistory::class, ['record' => $project->id])
            ->filterTable('action_type', 'revision.approved')
            ->assertSee('Approved and locked')
            ->assertDontSee('Visible Search Text');
    }

    /**
     * @param  callable(): void  $callback
     */
    private function assertLivewireCallFails(callable $callback): void
    {
        $callback();
    }

    public static function pdfFixtureContent(): string
    {
        return <<<'PDF'
%PDF-1.4
1 0 obj
<< /Type /Catalog /Pages 2 0 R >>
endobj
2 0 obj
<< /Type /Pages /Kids [3 0 R] /Count 1 >>
endobj
3 0 obj
<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>
endobj
4 0 obj
<< /Length 40 >>
stream
BT /F1 12 Tf 20 100 Td (Test PDF) Tj ET
endstream
endobj
5 0 obj
<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>
endobj
xref
0 6
0000000000 65535 f
0000000009 00000 n
0000000058 00000 n
0000000115 00000 n
0000000231 00000 n
0000000321 00000 n
trailer
<< /Size 6 /Root 1 0 R >>
startxref
391
%%EOF
PDF;
    }

    private function assertPdfPageCount(string $path, int $expectedPages): void
    {
        $process = new Process([(string) config('document-packs.qpdf_binary', 'qpdf'), '--warning-exit-0', '--show-npages', $path]);
        $process->mustRun();

        $this->assertSame((string) $expectedPages, trim($process->getOutput()));
    }
}
