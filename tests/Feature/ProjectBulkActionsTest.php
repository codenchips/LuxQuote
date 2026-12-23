<?php

namespace Tests\Feature;

use App\Enums\ProjectStatus;
use App\Enums\ProjectVisibility;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Filament\Resources\Projects\Tables\ProjectsTable;
use App\Models\PermissionGroup;
use App\Models\Project;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Enums\RecordCheckboxPosition;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProjectBulkActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_bulk_archive_updates_the_selected_projects(): void
    {
        $user = User::factory()->admin()->create();
        $projects = Project::factory()->count(2)->for($user)->create(['status' => ProjectStatus::InProgress]);
        $other = Project::factory()->for($user)->create(['status' => ProjectStatus::InProgress]);
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::bootCurrentPanel();

        $component = Livewire::test(ListProjects::class);
        $this->assertSame(RecordCheckboxPosition::AfterCells, $component->instance()->getTable()->getRecordCheckboxPosition());
        $this->assertSame(RecordActionsPosition::AfterColumns, $component->instance()->getTable()->getRecordActionsPosition());

        $component
            ->assertSee('project-bulk-action', false)
            ->set('bulkProjectAction', 'archive')
            ->callTableBulkAction('applyProjectBulkAction', $projects);

        $this->assertSame(ProjectStatus::Archived, $projects[0]->fresh()->status);
        $this->assertSame(ProjectStatus::Archived, $projects[1]->fresh()->status);
        $this->assertSame(ProjectStatus::InProgress, $other->fresh()->status);
    }

    public function test_bulk_owner_and_status_dialogs_apply_selected_values(): void
    {
        $user = User::factory()->admin()->create();
        $newOwner = User::factory()->create();
        $projects = Project::factory()->count(2)->for($user)->create(['status' => ProjectStatus::Draft]);
        $this->actingAs($user);

        Livewire::test(ListProjects::class)
            ->set('bulkProjectAction', 'status')
            ->callTableBulkAction('applyProjectBulkAction', $projects, ['status' => 'in_progress']);
        $this->assertSame(ProjectStatus::InProgress, $projects[0]->fresh()->status);
        $this->assertSame(ProjectStatus::InProgress, $projects[1]->fresh()->status);

        Livewire::test(ListProjects::class)
            ->set('bulkProjectAction', 'owner')
            ->callTableBulkAction('applyProjectBulkAction', $projects, ['owner_id' => $newOwner->id]);
        $this->assertSame($newOwner->id, $projects[0]->fresh()->user_id);
        $this->assertSame($newOwner->email, $projects[1]->fresh()->created_by_email);
    }

    public function test_unavailable_team_visibility_cannot_be_submitted(): void
    {
        $user = User::factory()->admin()->create();
        $project = Project::factory()->for($user)->create();
        $this->actingAs($user);

        $this->expectException(ValidationException::class);
        ProjectsTable::applyBulkAction(new Collection([$project]), 'visibility', ['visibility' => 'team:999999']);
    }

    public function test_bulk_owner_reassignment_requires_ownership_of_every_project(): void
    {
        $admin = User::factory()->admin()->create();
        $other = User::factory()->create();
        $target = User::factory()->create();
        $owned = Project::factory()->for($admin)->create();
        $notOwned = Project::factory()->for($other)->create();
        $this->actingAs($admin);

        try {
            ProjectsTable::applyBulkAction(new Collection([$owned, $notOwned]), 'owner', ['owner_id' => $target->id]);
            $this->fail('A project was reassigned by someone other than its owner.');
        } catch (AuthorizationException $exception) {
            $this->assertSame($admin->id, $owned->fresh()->user_id);
            $this->assertSame($other->id, $notOwned->fresh()->user_id);
        }
    }

    public function test_bulk_owner_dialog_explains_when_a_selected_project_belongs_to_someone_else(): void
    {
        $admin = User::factory()->admin()->create();
        $other = User::factory()->create();
        $target = User::factory()->create();
        $owned = Project::factory()->for($admin)->create();
        $notOwned = Project::factory()->for($other)->create();
        $this->actingAs($admin);

        Livewire::test(ListProjects::class)
            ->set('bulkProjectAction', 'owner')
            ->callTableBulkAction('applyProjectBulkAction', [$owned, $notOwned], ['owner_id' => $target->id])
            ->assertHasActionErrors(['owner_id'])
            ->assertActionMounted();

        $this->assertSame($admin->id, $owned->fresh()->user_id);
        $this->assertSame($other->id, $notOwned->fresh()->user_id);
    }

    public function test_bulk_visibility_changes_all_selected_projects(): void
    {
        $user = User::factory()->admin()->create();
        $projects = Project::factory()->count(2)->for($user)->create(['visibility' => ProjectVisibility::Open]);
        $this->actingAs($user);

        Livewire::test(ListProjects::class)
            ->set('bulkProjectAction', 'visibility')
            ->callTableBulkAction('applyProjectBulkAction', $projects, ['visibility' => 'private']);

        $this->assertSame(ProjectVisibility::Private, $projects[0]->fresh()->visibility);
        $this->assertSame(ProjectVisibility::Private, $projects[1]->fresh()->visibility);
    }

    public function test_unavailable_status_cannot_be_submitted(): void
    {
        $user = User::factory()->admin()->create();
        $project = Project::factory()->for($user)->create();
        $this->actingAs($user);

        $this->expectException(ValidationException::class);
        ProjectsTable::applyBulkAction(new Collection([$project]), 'status', ['status' => 'approved']);
    }

    public function test_user_without_project_update_permission_cannot_apply_bulk_actions(): void
    {
        $group = PermissionGroup::create(['name' => 'No permissions', 'slug' => 'no-bulk-permissions']);
        $user = User::factory()->create(['permission_group_id' => $group->id]);
        $project = Project::factory()->for($user)->create();
        $this->actingAs($user);

        $this->expectException(HttpException::class);
        ProjectsTable::applyBulkAction(new Collection([$project]), 'archive', []);
    }
}
