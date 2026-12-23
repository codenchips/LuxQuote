<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Filament\Resources\Projects\Pages\ViewProject;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Models\Project;
use App\Models\User;
use App\Services\SalesforceProjectRefreshService;
use App\Services\SalesforceService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BusinessUnitAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_user_requires_at_least_one_valid_business_unit(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $data = ['name' => 'New User', 'email' => 'new@example.com', 'password' => 'secret123', 'password_confirmation' => 'secret123'];

        Livewire::test(CreateUser::class)->fillForm($data + ['business_units' => []])->call('create')->assertHasFormErrors(['business_units']);
        Livewire::test(CreateUser::class)->fillForm($data + ['business_units' => ['IMD', 'Olson']])->call('create')->assertHasNoFormErrors();
        $this->assertSame(['IMD', 'Olson'], User::where('email', 'new@example.com')->firstOrFail()->business_units);
    }

    public function test_profile_displays_units_without_allowing_the_user_to_change_them(): void
    {
        $user = User::factory()->create(['business_units' => ['Lighting', 'Olson']]);
        $this->actingAs($user);

        Livewire::test(EditProfile::class)
            ->assertSee('Lighting')
            ->assertSee('Olson')
            ->set('data.business_units', ['IMD'])
            ->call('save');
        $this->assertSame(['Lighting', 'Olson'], $user->fresh()->business_units);
    }

    public function test_new_local_project_requires_the_user_to_choose_an_assigned_business_unit(): void
    {
        $this->actingAs(User::factory()->admin()->create(['business_units' => ['Lighting', 'IMD']]));
        $data = ['salesforce_project' => false, 'name' => 'New project', 'customer_name' => 'Customer', 'reference_number' => 'BU-123'];

        Livewire::test(ListProjects::class)->callAction('create', $data)->assertHasActionErrors(['business_unit']);
        Livewire::test(ListProjects::class)->callAction('create', $data + ['business_unit' => 'IMD'])->assertHasNoActionErrors();
        $this->assertSame('IMD', Project::where('reference_number', 'BU-123')->firstOrFail()->business_unit);
    }

    public function test_projects_are_limited_to_assigned_business_units_even_for_administrators(): void
    {
        $user = User::factory()->admin()->create(['business_units' => ['Lighting']]);
        $visible = Project::factory()->create(['business_unit' => 'Lighting']);
        $hidden = Project::factory()->create(['business_unit' => 'IMD']);
        $this->actingAs($user);

        Livewire::test(ListProjects::class)->assertCanSeeTableRecords([$visible])->assertCanNotSeeTableRecords([$hidden]);
        $this->assertTrue($visible->isVisibleTo($user));
        $this->assertFalse($hidden->isVisibleTo($user));
        $this->post(route('projects.lock.release', $hidden))->assertForbidden();
    }

    public function test_project_list_business_unit_filter_respects_access_and_column_is_hidden_by_default(): void
    {
        $user = User::factory()->admin()->create(['business_units' => ['Lighting', 'IMD']]);
        $lighting = Project::factory()->create(['business_unit' => 'Lighting']);
        $imd = Project::factory()->create(['business_unit' => 'IMD']);
        $olson = Project::factory()->create(['business_unit' => 'Olson']);
        $this->actingAs($user);

        $component = Livewire::test(ListProjects::class)
            ->assertCanSeeTableRecords([$lighting, $imd])
            ->assertCanNotSeeTableRecords([$olson]);
        $columns = $component->instance()->getTable()->getColumns();
        $this->assertTrue($columns['business_unit']->isToggledHiddenByDefault());
        $this->assertLessThan(array_search('business_unit', array_keys($columns)), array_search('visibility', array_keys($columns)));
        $this->assertLessThan(array_search('last_edited_at', array_keys($columns)), array_search('business_unit', array_keys($columns)));
        $component->filterTable('business_unit', ['IMD'])
            ->assertCanSeeTableRecords([$imd])
            ->assertCanNotSeeTableRecords([$lighting, $olson]);
        $component->filterTable('business_unit', ['Olson'])
            ->assertCanNotSeeTableRecords([$lighting, $imd, $olson]);
    }

    public function test_existing_project_details_display_the_business_unit_as_read_only(): void
    {
        $user = User::factory()->admin()->create(['business_units' => ['Lighting', 'Olson']]);
        $project = Project::factory()->for($user)->create(['business_unit' => 'Lighting']);
        $this->actingAs($user);

        Livewire::test(ViewProject::class, ['record' => $project->getRouteKey()])
            ->mountAction('editProject')
            ->assertSchemaComponentVisible('business_unit', 'mountedActionSchema0')
            ->assertActionDataSet(['business_unit' => 'Lighting'])
            ->setActionData(['business_unit' => 'Olson'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('Lighting', $project->fresh()->business_unit);
    }

    public function test_salesforce_refresh_dialog_offers_the_business_unit_when_salesforce_provides_it(): void
    {
        $user = User::factory()->admin()->create(['business_units' => ['Lighting', 'Olson']]);
        $project = Project::factory()->for($user)->create(['business_unit' => 'Lighting', 'salesforce_project' => true, 'salesforce_id' => '006000000000001AAA']);
        $this->actingAs($user);
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->once()->andReturn(['Id' => $project->salesforce_id, 'Business_Unit__c' => 'Olson']);

        $component = Livewire::test(ViewProject::class, ['record' => $project->getRouteKey()])
            ->mountAction('editProject')
            ->mountAction(TestAction::make('refreshSalesforceProject')->schemaComponent('salesforceRefreshActions', 'mountedActionSchema0'));

        $token = $component->instance()->mountedActions[1]['data']['refresh_token'];
        $service = app(SalesforceProjectRefreshService::class);
        $this->assertSame('Business Unit', $service->fieldLabels($project, $token)['business_unit']);
        $this->assertSame('Current: Lighting → Salesforce: Olson', $service->fieldDescriptions($project, $token)['business_unit']);

        $component->setActionData(['selected_fields' => ['business_unit']])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('Olson', $project->fresh()->business_unit);
        $this->assertSame('Olson', $component->instance()->mountedActions[0]['data']['business_unit']);
    }

    public function test_salesforce_refresh_can_apply_a_recognised_business_unit(): void
    {
        $user = User::factory()->admin()->create(['business_units' => ['Lighting', 'Olson']]);
        $project = Project::factory()->for($user)->create(['business_unit' => 'Lighting', 'salesforce_project' => true, 'salesforce_id' => '006000000000001AAA']);
        $this->actingAs($user);
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->once()->andReturn(['Id' => $project->salesforce_id, 'Business_Unit__c' => 'Olson']);
        $service = app(SalesforceProjectRefreshService::class);
        $preview = $service->preview($project);
        $this->assertSame('Olson', $preview['attributes']['business_unit']);
        $this->assertTrue($service->refresh($project, $preview['token'], ['business_unit'])['success']);
        $this->assertSame('Olson', $project->fresh()->business_unit);
    }

    public function test_salesforce_refresh_leaves_business_unit_alone_when_field_is_unavailable(): void
    {
        $user = User::factory()->admin()->create();
        $project = Project::factory()->for($user)->create(['business_unit' => 'Lighting', 'salesforce_project' => true, 'salesforce_id' => '006000000000001AAA']);
        $this->actingAs($user);
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->once()->andReturn(['Id' => $project->salesforce_id]);
        $preview = app(SalesforceProjectRefreshService::class)->preview($project);
        $this->assertTrue($preview['success']);
        $this->assertArrayNotHasKey('business_unit', $preview['attributes']);
        $this->assertSame('Lighting', $project->fresh()->business_unit);
    }
}
