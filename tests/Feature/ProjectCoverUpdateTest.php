<?php

namespace Tests\Feature;

use App\Enums\ProjectRevisionStatus;
use App\Enums\ProjectVisibility;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Filament\Resources\Projects\Pages\ViewProject;
use App\Models\Permission;
use App\Models\PermissionGroup;
use App\Models\Project;
use App\Models\ProjectArea;
use App\Models\ProjectRevision;
use App\Models\User;
use App\Services\ProjectCoverUpdater;
use App\Services\SalesforceProjectRefreshService;
use App\Services\SalesforceService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProjectCoverUpdateTest extends TestCase
{
    use RefreshDatabase;

    protected function migrateDatabases(): void
    {
        $this->artisan('migrate', ['--no-interaction' => true]);
    }

    public function test_cover_changes_require_confirmation_and_apply_to_existing_lines(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['has_cover' => true, 'cover_direction' => 'added', 'cover_1' => 5, 'cover_2' => 5, 'cover_3' => 0]);
        $line = $project->activeRevision->areas()->first()->lines()->create(['code' => 'TEST', 'qty' => 2, 'unit_price' => 100, 'cover_1' => 3, 'cover_2' => 4, 'cover_3' => 0]);

        $component = Livewire::test(ViewProject::class, ['record' => $project->id])
            ->mountAction('editProject')
            ->setActionData(['cover_1' => 10])
            ->callMountedAction();

        $this->assertSame('5.00', $project->fresh()->cover_1);
        $this->assertSame('3.00', $line->fresh()->cover_1);
        $component->assertActionMounted('confirmCoverChanges')
            ->setActionData(['override_treatment' => 'include'])
            ->callMountedAction();
        $this->assertSame('10.00', $project->fresh()->cover_1);
        $this->assertSame('10.00', $line->fresh()->cover_1);
        $this->assertSame('5.00', $line->fresh()->cover_2);
        $this->assertEqualsWithDelta(116.96, $line->fresh()->totalUnitPriceForProject($project->fresh()), 0.01);
    }

    public function test_cancel_keeps_project_and_existing_lines_unchanged(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['has_cover' => true, 'cover_1' => 5, 'cover_2' => 5, 'cover_3' => 0]);
        $line = $project->activeRevision->areas()->first()->lines()->create(['code' => 'TEST', 'qty' => 1, 'unit_price' => 100, 'cover_1' => 3]);
        $component = Livewire::test(ListProjects::class)
            ->mountTableAction('editProject', $project)
            ->setActionData(['cover_1' => 9])
            ->callMountedAction()
            ->assertActionMounted('confirmCoverChanges');
        $component->call('unmountAction');
        $this->assertSame('5.00', $project->fresh()->cover_1);
        $this->assertSame('3.00', $line->fresh()->cover_1);
    }

    public function test_project_list_confirmation_applies_cover_to_lines(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['has_cover' => true, 'cover_direction' => 'deducted', 'cover_1' => 5, 'cover_2' => 5, 'cover_3' => 0]);
        $line = $project->activeRevision->areas()->first()->lines()->create(['code' => 'TEST', 'qty' => 2, 'unit_price' => 100, 'cover_1' => 5]);

        Livewire::test(ListProjects::class)
            ->mountTableAction('editProject', $project)
            ->setActionData(['cover_1' => 10])
            ->callMountedAction()
            ->assertActionMounted('confirmCoverChanges')
            ->callMountedAction();

        $this->assertSame('10.00', $line->fresh()->cover_1);
        $this->assertSame(85.5, $line->fresh()->netUnitPriceForProject($project->fresh()));
    }

    public function test_keeping_overrides_preserves_only_values_that_differ_from_previous_project_cover(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['has_cover' => true, 'cover_direction' => 'added', 'cover_1' => 5, 'cover_2' => 5, 'cover_3' => 0]);
        $area = $project->activeRevision->areas()->first();
        $override = $area->lines()->create(['code' => 'OVERRIDE', 'qty' => 1, 'unit_price' => 100, 'cover_1' => 8, 'cover_2' => 5, 'cover_3' => null]);
        $standard = $area->lines()->create(['code' => 'STANDARD', 'qty' => 1, 'unit_price' => 100, 'cover_1' => 5, 'cover_2' => 5, 'cover_3' => 0]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->mountAction('editProject')
            ->setActionData(['cover_1' => 10, 'cover_2' => 7, 'cover_3' => 2])
            ->callMountedAction()
            ->assertActionMounted('confirmCoverChanges')
            ->setActionData(['override_treatment' => 'exclude'])
            ->callMountedAction();

        $this->assertSame(['8.00', '7.00', '2.00'], array_values($override->fresh()->only(['cover_1', 'cover_2', 'cover_3'])));
        $this->assertSame(['10.00', '7.00', '2.00'], array_values($standard->fresh()->only(['cover_1', 'cover_2', 'cover_3'])));
        $this->assertSame('10.00', $project->fresh()->cover_1);
    }

    public function test_disabling_cover_can_retain_overrides_without_applying_them_to_prices(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['has_cover' => true, 'cover_direction' => 'added', 'cover_1' => 5, 'cover_2' => 5, 'cover_3' => 0]);
        $line = $project->activeRevision->areas()->first()->lines()->create(['code' => 'OVERRIDE', 'qty' => 1, 'unit_price' => 100, 'cover_1' => 8, 'cover_2' => 5]);

        app(ProjectCoverUpdater::class)->save($project, ['has_cover' => false], true, false);

        $this->assertFalse($project->fresh()->has_cover);
        $this->assertSame('8.00', $line->fresh()->cover_1);
        $this->assertNull($line->fresh()->cover_2);
        $this->assertSame(100.0, $line->fresh()->totalUnitPriceForProject($project->fresh()));

        app(ProjectCoverUpdater::class)->save($project, ['has_cover' => true, 'cover_direction' => 'added', 'cover_1' => 10, 'cover_2' => 7, 'cover_3' => 0], true, false);

        $this->assertSame('8.00', $line->fresh()->cover_1);
        $this->assertSame('7.00', $line->fresh()->cover_2);
        $this->assertEqualsWithDelta(116.88, $line->fresh()->totalUnitPriceForProject($project->fresh()), 0.01);
    }

    public function test_disabling_cover_clears_existing_line_overrides_and_restores_base_price(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['has_cover' => true, 'cover_direction' => 'added', 'cover_1' => 10, 'cover_2' => 0, 'cover_3' => 0, 'visibility' => ProjectVisibility::Private]);
        $line = $project->activeRevision->areas()->first()->lines()->create(['code' => 'TEST', 'qty' => 1, 'unit_price' => 100, 'cover_1' => 10]);
        app(ProjectCoverUpdater::class)->save($project, ['has_cover' => false], true);
        $this->assertFalse($project->fresh()->has_cover);
        $this->assertSame(ProjectVisibility::Private, $project->fresh()->visibility);
        $this->assertNull($line->fresh()->cover_1);
        $this->assertSame(100.0, $line->fresh()->totalUnitPriceForProject($project->fresh()));
    }

    public function test_unconfirmed_or_unauthorised_changes_are_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $project = Project::factory()->create(['has_cover' => true, 'cover_1' => 5, 'cover_2' => 5, 'cover_3' => 0]);
        $project->activeRevision->areas()->first()->lines()->create(['code' => 'TEST', 'qty' => 1, 'unit_price' => 100]);
        try {
            app(ProjectCoverUpdater::class)->save($project, ['has_cover' => true, 'cover_1' => 9, 'cover_2' => 5, 'cover_3' => 0], false);
            $this->fail('An unconfirmed change was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame('5.00', $project->fresh()->cover_1);
        $project->activeRevision->update(['status' => ProjectRevisionStatus::Approved]);
        $this->expectException(HttpException::class);
        app(ProjectCoverUpdater::class)->save($project, ['has_cover' => false], true);
    }

    public function test_user_without_cover_permission_cannot_change_project_or_line_cover(): void
    {
        $group = PermissionGroup::create(['name' => 'No cover editing', 'slug' => 'no-cover-editing', 'is_system' => false]);
        $group->permissions()->attach(Permission::whereIn('key', ['projects.update-details', 'pricing.view'])->pluck('id'));
        $user = User::factory()->create(['permission_group_id' => $group->id]);
        $this->actingAs($user);
        $project = Project::factory()->create(['has_cover' => true, 'cover_1' => 5, 'cover_2' => 5, 'cover_3' => 0]);
        $line = $project->activeRevision->areas()->first()->lines()->create(['code' => 'TEST', 'qty' => 1, 'unit_price' => 100, 'cover_1' => 5]);
        app(ProjectCoverUpdater::class)->save($project, ['has_cover' => true, 'cover_1' => 9, 'cover_2' => 5, 'cover_3' => 0], true);
        $this->assertSame('5.00', $project->fresh()->cover_1);
        $this->assertSame('5.00', $line->fresh()->cover_1);
    }

    public function test_salesforce_refresh_can_skip_cover_or_apply_it_to_existing_lines(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['salesforce_project' => true, 'salesforce_id' => '006000000000001AAA', 'has_cover' => true, 'cover_1' => 3, 'cover_2' => 5, 'cover_3' => 0]);
        $line = $project->activeRevision->areas()->first()->lines()->create(['code' => 'TEST', 'qty' => 1, 'unit_price' => 100, 'cover_1' => 3]);
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->twice()->andReturn(['Name' => 'New Name', 'CEF_Cover__c' => 8]);

        $component = Livewire::test(ViewProject::class, ['record' => $project->id])
            ->mountAction('editProject')
            ->mountAction(TestAction::make('refreshSalesforceProject')->schemaComponent('salesforceRefreshActions', 'mountedActionSchema0'))
            ->setActionData(['selected_fields' => ['name'], 'refresh_cover' => 'no'])
            ->callMountedAction();
        $this->assertSame('New Name', $project->fresh()->name);
        $this->assertSame('3.00', $project->fresh()->cover_1);
        $this->assertSame('3.00', $line->fresh()->cover_1);

        $component->mountAction(TestAction::make('refreshSalesforceProject')->schemaComponent('salesforceRefreshActions', 'mountedActionSchema0'))
            ->setActionData(['selected_fields' => [], 'refresh_cover' => 'yes'])
            ->callMountedAction();
        $this->assertSame('8.00', $project->fresh()->cover_1);
        $this->assertSame('8.00', $line->fresh()->cover_1);
        $this->assertSame('deducted', $project->fresh()->cover_direction);
    }

    public function test_salesforce_cover_refresh_requires_explicit_confirmation(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['salesforce_project' => true, 'salesforce_id' => '006000000000001AAA', 'has_cover' => true, 'cover_1' => 3]);
        $this->mock(SalesforceService::class)->shouldReceive('getOpportunityById')->once()->andReturn(['CEF_Cover__c' => 8]);
        $service = app(SalesforceProjectRefreshService::class);
        $preview = $service->preview($project);
        $this->assertFalse($service->refresh($project, $preview['token'], ['cover_1'])['success']);
        $this->assertSame('3.00', $project->fresh()->cover_1);
    }

    public function test_cover_application_updates_only_active_revision_and_invalidates_validation(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $project = Project::factory()->create(['has_cover' => true, 'cover_direction' => 'added', 'cover_1' => 5, 'cover_2' => 5, 'cover_3' => 0]);
        $activeLine = $project->activeRevision->areas()->first()->lines()->create(['code' => 'ACTIVE', 'qty' => 1, 'unit_price' => 100, 'cover_1' => 5]);
        $oldRevision = ProjectRevision::create(['project_id' => $project->id, 'revision_number' => 2, 'created_by' => $user->id]);
        $oldArea = ProjectArea::create(['project_id' => $project->id, 'project_revision_id' => $oldRevision->id, 'name' => 'Old area', 'sort_order' => 0]);
        $oldLine = $oldArea->lines()->create(['code' => 'OLD', 'qty' => 1, 'unit_price' => 100, 'cover_1' => 5]);
        $oldRevision->update(['status' => ProjectRevisionStatus::Approved]);
        $project->activeRevision->update(['validated' => true, 'validated_at' => now(), 'validated_by' => $user->id]);

        app(ProjectCoverUpdater::class)->save($project, ['has_cover' => true, 'cover_direction' => 'added', 'cover_1' => 10, 'cover_2' => 5, 'cover_3' => 0], true);

        $this->assertSame('10.00', $activeLine->fresh()->cover_1);
        $this->assertSame('5.00', $oldLine->fresh()->cover_1);
        $this->assertSame(ProjectRevisionStatus::Approved, $oldRevision->fresh()->status);
        $this->assertFalse($project->activeRevision->fresh()->validated);
    }

    public function test_cover_change_without_lines_saves_without_confirmation(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $project = Project::factory()->create(['has_cover' => false]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->mountAction('editProject')
            ->setActionData(['has_cover' => true, 'cover_direction' => 'added', 'cover_1' => 10, 'cover_2' => 5, 'cover_3' => 0])
            ->callMountedAction()
            ->assertActionNotMounted('confirmCoverChanges');

        $this->assertTrue($project->fresh()->has_cover);
        $this->assertSame('10.00', $project->fresh()->cover_1);
    }
}
