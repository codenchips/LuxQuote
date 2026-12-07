<?php

namespace Tests\Feature;

use App\Filament\Pages\SalesforceCustomers;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Permission;
use App\Models\Project;
use App\Models\SalesforceCustomerDefault;
use App\Models\User;
use App\Services\SalesforceService;
use Filament\Actions\Testing\TestAction;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SalesforceCustomerDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private const AccountId = '001000000000001AAA';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function fakeCustomer(): void
    {
        $record = ['Id' => self::AccountId, 'Name' => 'Example customer', 'Type' => 'Contractor', 'CreatedDate' => '2025-10-23T15:29:47.000+0000', 'Website' => 'https://example.com', 'Industry' => 'Lighting', 'Description' => 'Unused description'];
        $service = $this->mock(SalesforceService::class);
        $service->shouldReceive('getOpportunityStageOptions')->andReturn([]);
        $service->shouldReceive('getAccounts')->andReturn(new LengthAwarePaginator(collect([$record])->keyBy('Id'), 1, 25));
        $service->shouldReceive('getAccountDetails')->with(self::AccountId)->andReturn($record);
        $service->shouldReceive('getAccountTypeOptions')->andReturn(['Contractor' => 'Contractor', 'Consultant' => 'Consultant']);
        $service->shouldReceive('getAccountOwnerOptions')->andReturn([]);
    }

    public function test_saved_customer_cover_values_are_preserved_when_fallback_changes(): void
    {
        SalesforceCustomerDefault::factory()->create(['salesforce_account_id' => self::AccountId, 'cover_1' => 5, 'cover_2' => 5, 'cover_3' => 5]);

        $this->assertSame(['cover_1' => '5.00', 'cover_2' => '5.00', 'cover_3' => '5.00', 'cover_direction' => 'added'], SalesforceCustomerDefault::coverValues(self::AccountId));
    }

    public function test_manager_can_save_defaults_by_customer_id_without_updating_salesforce_fields_or_existing_projects(): void
    {
        $this->actingAs(User::factory()->manager()->create());
        $this->fakeCustomer();
        $existing = Project::factory()->create(['cover_1' => 17, 'cover_2' => 8, 'cover_3' => 2, 'cover_direction' => 'added']);
        $component = Livewire::test(SalesforceCustomers::class)
            ->mountTableAction('viewRecord', self::AccountId)
            ->assertActionDataSet(['cover_1' => '5', 'cover_2' => '5', 'cover_3' => '0', 'cover_direction' => 'added'])
            ->assertActionDataSet(['CreatedDate' => '23/10/2025'])
            ->assertFormFieldDoesNotExist('Website')
            ->assertFormFieldDoesNotExist('Industry')
            ->assertFormFieldDoesNotExist('Description')
            ->assertFormFieldDisabled('Name')->assertFormFieldDisabled('Type')
            ->assertFormFieldEnabled('cover_1')->assertFormFieldEnabled('cover_direction')
            ->assertDontSee('Salesforce Account ID');
        $schema = $component->instance()->getMountedAction()->getSchema(Schema::make($component->instance()));
        $addresses = collect($schema->getComponents())->filter(fn ($component): bool => $component instanceof Section);
        $this->assertCount(2, $addresses);
        foreach ($addresses as $address) {
            $this->assertTrue($address->isCollapsible());
            $this->assertTrue($address->isCollapsed());
        }
        $component->set('mountedActions.0.data.Id', '001000000000002AAA')
            ->set('mountedActions.0.data.Name', 'Forged name')
            ->setActionData(['cover_1' => 7, 'cover_2' => 6, 'cover_3' => 0, 'cover_direction' => 'deducted'])
            ->callMountedTableAction()->assertHasNoActionErrors()->assertNotified('Customer cover defaults saved');
        $this->assertDatabaseHas('salesforce_customer_defaults', ['salesforce_account_id' => self::AccountId, 'cover_1' => 7, 'cover_2' => 6, 'cover_3' => 0, 'cover_direction' => 'deducted']);
        $this->assertDatabaseCount('salesforce_customer_defaults', 1);
        $this->assertSame('17.00', $existing->fresh()->cover_1);
        $this->assertSame('added', $existing->fresh()->cover_direction);
        $this->assertSame(['cover_1' => '5.00', 'cover_2' => '5.00', 'cover_3' => '0.00', 'cover_direction' => 'added'], SalesforceCustomerDefault::coverValues('001000000000002AAA'));
        Livewire::test(SalesforceCustomers::class)->mountTableAction('viewRecord', self::AccountId)
            ->assertActionDataSet(['cover_1' => '7', 'cover_2' => '6', 'cover_3' => '0', 'cover_direction' => 'deducted']);
        Http::assertNothingSent();
    }

    public function test_cover_permission_alone_cannot_save_customer_defaults(): void
    {
        $actor = User::factory()->manager()->create();
        $actor->permissionGroup->permissions()->detach(Permission::where('key', 'salesforce.customers.update')->value('id'));
        $this->actingAs($actor);
        $this->fakeCustomer();
        $component = Livewire::test(SalesforceCustomers::class)->mountTableAction('viewRecord', self::AccountId)
            ->assertFormFieldDisabled('cover_1')->assertFormFieldDisabled('cover_direction');
        $this->assertNull($component->instance()->getMountedAction()->getModalSubmitAction());
        $component->set('mountedActions.0.data.cover_1', 99)->set('mountedActions.0.data.cover_direction', 'deducted')->callMountedTableAction()->assertForbidden();
        $this->assertDatabaseCount('salesforce_customer_defaults', 0);
    }

    public function test_cover_defaults_reject_fractional_percentages(): void
    {
        $this->actingAs(User::factory()->manager()->create());
        $this->fakeCustomer();

        Livewire::test(SalesforceCustomers::class)->mountTableAction('viewRecord', self::AccountId)
            ->setActionData(['cover_1' => '1.5', 'cover_2' => '2.5', 'cover_3' => '3.5'])
            ->callMountedTableAction()->assertHasActionErrors(['cover_1' => 'multiple_of', 'cover_2' => 'multiple_of', 'cover_3' => 'multiple_of']);

        $this->assertDatabaseCount('salesforce_customer_defaults', 0);
    }

    public function test_customer_edit_requires_price_visibility_and_defaults_never_leak_without_it(): void
    {
        $actor = User::factory()->manager()->create();
        $actor->permissionGroup->permissions()->detach(Permission::where('key', 'pricing.view')->value('id'));
        $this->actingAs($actor);
        $this->fakeCustomer();
        $component = Livewire::test(SalesforceCustomers::class)->mountTableAction('viewRecord', self::AccountId)->assertDontSee('Default Cover (applied to new projects)');
        $this->assertArrayNotHasKey('cover_1', $component->instance()->mountedActions[0]['data']);
        $this->assertArrayNotHasKey('cover_direction', $component->instance()->mountedActions[0]['data']);
        $component->callMountedTableAction()->assertForbidden();
    }

    public function test_cover_defaults_validate_all_three_percentages(): void
    {
        $this->actingAs(User::factory()->manager()->create());
        $this->fakeCustomer();
        Livewire::test(SalesforceCustomers::class)->mountTableAction('viewRecord', self::AccountId)
            ->setActionData(['cover_1' => -1, 'cover_2' => 1000, 'cover_3' => 'abc'])
            ->callMountedTableAction()->assertHasActionErrors(['cover_1', 'cover_2', 'cover_3']);
        $this->assertDatabaseCount('salesforce_customer_defaults', 0);
    }

    public function test_revoked_customer_edit_permission_prevents_saving_an_open_dialog(): void
    {
        $actor = User::factory()->manager()->create();
        $this->actingAs($actor);
        $this->fakeCustomer();
        $component = Livewire::test(SalesforceCustomers::class)->mountTableAction('viewRecord', self::AccountId);
        $actor->permissionGroup->permissions()->detach(Permission::where('key', 'salesforce.customers.update')->value('id'));
        $actor->unsetRelation('permissionGroup');
        $component->callMountedTableAction()->assertForbidden();
        $this->assertDatabaseCount('salesforce_customer_defaults', 0);
    }

    /** @return array<string, array{bool, string}> */
    public static function customerDefaults(): array
    {
        return ['initial Added defaults' => [false, 'added'], 'saved Added defaults' => [true, 'added'], 'saved Deducted defaults' => [true, 'deducted']];
    }

    #[DataProvider('customerDefaults')]
    public function test_new_projects_use_verified_customer_defaults_even_when_pending_data_names_another_account(bool $hasSavedDefaults, string $direction): void
    {
        $actor = User::factory()->admin()->create();
        $this->actingAs($actor);
        if ($hasSavedDefaults) {
            SalesforceCustomerDefault::factory()->create(['salesforce_account_id' => self::AccountId, 'cover_1' => 8, 'cover_2' => 4, 'cover_3' => 2, 'cover_direction' => $direction]);
        }
        SalesforceCustomerDefault::factory()->create(['salesforce_account_id' => '001000000000002AAA', 'cover_1' => 99]);
        $opportunity = ['Id' => '006000000000001AAA', 'Name' => 'NEW CUSTOMER PROJECT', 'Project_Reference_Number__c' => 'CUSTOMER-001', 'AccountId' => self::AccountId, 'CEF_Cover__c' => 80];
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->with($opportunity['Id'])->andReturn($opportunity);
        Livewire::test(ListProjects::class)->mountAction('create')->setActionData([
            'salesforce_project' => true, 'salesforce_id' => $opportunity['Id'],
            'salesforce_reference_id' => $opportunity['Id'],
            'salesforce_pending_data' => json_encode(array_replace($opportunity, ['AccountId' => '001000000000002AAA'])),
            'name' => $opportunity['Name'], 'reference_number' => $opportunity['Project_Reference_Number__c'],
            'customer_name' => 'Customer', 'created_by_email' => $actor->email, 'date' => now()->toDateString(),
        ])->callAction(TestAction::make('confirm_salesforce')->schemaComponent('salesforcePopulateActions', 'mountedActionSchema0'))
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertDatabaseHas('projects', ['salesforce_id' => $opportunity['Id'], 'has_cover' => true, 'cover_direction' => $direction, 'cover_1' => $hasSavedDefaults ? 8 : 5, 'cover_2' => $hasSavedDefaults ? 4 : 5, 'cover_3' => $hasSavedDefaults ? 2 : 0]);
    }

    public function test_project_cover_overrides_do_not_change_customer_suggestions(): void
    {
        $actor = User::factory()->admin()->create();
        $this->actingAs($actor);
        SalesforceCustomerDefault::factory()->create(['salesforce_account_id' => self::AccountId, 'cover_1' => 8, 'cover_2' => 4, 'cover_3' => 2, 'cover_direction' => 'deducted']);
        $opportunity = ['Id' => '006000000000001AAA', 'Name' => 'CUSTOMER PROJECT', 'Project_Reference_Number__c' => 'CUSTOMER-002', 'AccountId' => self::AccountId];
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->andReturn($opportunity);

        Livewire::test(ListProjects::class)->mountAction('create')->setActionData([
            'salesforce_project' => true, 'salesforce_id' => $opportunity['Id'], 'salesforce_reference_id' => $opportunity['Id'],
            'salesforce_pending_data' => json_encode($opportunity), 'name' => $opportunity['Name'],
            'reference_number' => $opportunity['Project_Reference_Number__c'], 'customer_name' => 'Customer',
            'created_by_email' => $actor->email, 'date' => now()->toDateString(),
        ])->callAction(TestAction::make('confirm_salesforce')->schemaComponent('salesforcePopulateActions', 'mountedActionSchema0'))
            ->setActionData(['cover_1' => 12, 'cover_2' => 0, 'cover_3' => 9, 'cover_direction' => 'added'])
            ->callMountedAction()->assertHasNoActionErrors();

        $this->assertDatabaseHas('projects', ['salesforce_id' => $opportunity['Id'], 'has_cover' => true, 'cover_1' => 12, 'cover_2' => 0, 'cover_3' => 9, 'cover_direction' => 'added']);
        $this->assertDatabaseHas('salesforce_customer_defaults', ['salesforce_account_id' => self::AccountId, 'cover_1' => 8, 'cover_2' => 4, 'cover_3' => 2, 'cover_direction' => 'deducted']);
    }

    public function test_project_creator_can_turn_off_suggested_cover(): void
    {
        $actor = User::factory()->admin()->create();
        $this->actingAs($actor);
        SalesforceCustomerDefault::factory()->create(['salesforce_account_id' => self::AccountId]);
        $opportunity = ['Id' => '006000000000001AAA', 'Name' => 'CUSTOMER PROJECT', 'Project_Reference_Number__c' => 'CUSTOMER-003', 'AccountId' => self::AccountId];
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->andReturn($opportunity);

        Livewire::test(ListProjects::class)->mountAction('create')->setActionData([
            'salesforce_project' => true, 'salesforce_id' => $opportunity['Id'], 'salesforce_reference_id' => $opportunity['Id'],
            'salesforce_pending_data' => json_encode($opportunity), 'name' => $opportunity['Name'],
            'reference_number' => $opportunity['Project_Reference_Number__c'], 'customer_name' => 'Customer',
            'created_by_email' => $actor->email, 'date' => now()->toDateString(),
        ])->callAction(TestAction::make('confirm_salesforce')->schemaComponent('salesforcePopulateActions', 'mountedActionSchema0'))
            ->setActionData(['has_cover' => false])
            ->callMountedAction()->assertHasNoActionErrors();

        $this->assertDatabaseHas('projects', ['salesforce_id' => $opportunity['Id'], 'has_cover' => false, 'cover_1' => null, 'cover_2' => null, 'cover_3' => null]);
        $this->assertDatabaseCount('salesforce_customer_defaults', 1);
    }

    public function test_project_creator_without_cover_permission_cannot_override_customer_suggestions(): void
    {
        $actor = User::factory()->manager()->create();
        $actor->permissionGroup->permissions()->detach(Permission::where('key', 'cover.update')->value('id'));
        $this->actingAs($actor);
        SalesforceCustomerDefault::factory()->create(['salesforce_account_id' => self::AccountId, 'cover_1' => 8, 'cover_2' => 4, 'cover_3' => 2, 'cover_direction' => 'deducted']);
        $opportunity = ['Id' => '006000000000001AAA', 'Name' => 'CUSTOMER PROJECT', 'Project_Reference_Number__c' => 'CUSTOMER-004', 'AccountId' => self::AccountId];
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->andReturn($opportunity);

        Livewire::test(ListProjects::class)->mountAction('create')->setActionData([
            'salesforce_project' => true, 'salesforce_id' => $opportunity['Id'], 'salesforce_reference_id' => $opportunity['Id'],
            'salesforce_pending_data' => json_encode($opportunity), 'name' => $opportunity['Name'],
            'reference_number' => $opportunity['Project_Reference_Number__c'], 'customer_name' => 'Customer',
            'created_by_email' => $actor->email, 'date' => now()->toDateString(),
            'has_cover' => false, 'cover_1' => 99, 'cover_direction' => 'added',
        ])->callMountedAction()->assertHasNoActionErrors();

        $this->assertDatabaseHas('projects', ['salesforce_id' => $opportunity['Id'], 'has_cover' => true, 'cover_1' => 8, 'cover_2' => 4, 'cover_3' => 2, 'cover_direction' => 'deducted']);
    }

    public function test_customer_cover_direction_must_be_added_or_deducted(): void
    {
        $this->actingAs(User::factory()->manager()->create());
        $this->fakeCustomer();
        Livewire::test(SalesforceCustomers::class)->mountTableAction('viewRecord', self::AccountId)
            ->setActionData(['cover_direction' => 'invalid'])
            ->callMountedTableAction()->assertHasActionErrors(['cover_direction']);
        $this->assertDatabaseCount('salesforce_customer_defaults', 0);
    }

    public function test_populating_new_project_form_uses_customer_cover_values_and_direction(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        SalesforceCustomerDefault::factory()->create([
            'salesforce_account_id' => self::AccountId,
            'cover_1' => 8, 'cover_2' => 4, 'cover_3' => 2, 'cover_direction' => 'deducted',
        ]);
        $opportunity = [
            'Id' => '006000000000001AAA', 'Name' => 'CUSTOMER FORM PROJECT',
            'Project_Reference_Number__c' => 'CUSTOMER-FORM-001',
            'AccountId' => self::AccountId, 'CEF_Cover__c' => 80,
            'Account' => ['Name' => 'Customer'],
        ];
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->andReturn($opportunity);
        Livewire::test(ListProjects::class)->mountAction('create')->setActionData([
            'salesforce_id' => $opportunity['Id'], 'salesforce_pending_data' => json_encode($opportunity),
        ])->callAction(TestAction::make('confirm_salesforce')->schemaComponent('salesforcePopulateActions', 'mountedActionSchema0'))
            ->assertActionDataSet(['has_cover' => true, 'cover_1' => '8.00', 'cover_2' => '4.00', 'cover_3' => '2.00', 'cover_direction' => 'deducted']);
    }

    public function test_account_types_use_active_salesforce_picklist_values_and_cache_metadata(): void
    {
        config(['services.salesforce.auth_method' => 'client_credentials', 'services.salesforce.url' => 'https://example.my.salesforce.com', 'services.salesforce.client_id' => 'test-client', 'services.salesforce.client_secret' => 'test-secret']);
        Http::fake([
            '*/services/oauth2/token' => Http::response(['access_token' => 'test-token', 'instance_url' => 'https://example.my.salesforce.com']),
            '*/sobjects/Account/describe' => Http::response(['fields' => [['name' => 'Type', 'picklistValues' => [
                ['active' => true, 'value' => 'Contractor', 'label' => 'Contractor'],
                ['active' => true, 'value' => 'Consultant', 'label' => 'Consultant'],
                ['active' => false, 'value' => 'Retired', 'label' => 'Retired'],
            ]]]]),
        ]);
        $service = app(SalesforceService::class);
        $this->assertSame(['Contractor' => 'Contractor', 'Consultant' => 'Consultant'], $service->getAccountTypeOptions());
        $service->getAccountTypeOptions();
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sobjects/Account/describe'));
    }

    public function test_customer_edit_permission_is_initially_only_in_admin_and_manager_groups(): void
    {
        User::factory()->manager()->create();
        $this->assertSame(['admin', 'manager'], Permission::where('key', 'salesforce.customers.update')->firstOrFail()->groups()->orderBy('slug')->pluck('slug')->all());
    }
}
