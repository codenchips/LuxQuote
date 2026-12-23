<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\Permission;
use App\Models\PermissionGroup;
use App\Models\Project;
use App\Models\ProjectPresence;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class AdminUserResourceTest extends TestCase
{
    use RefreshDatabase;

    private function adminUser(): User
    {
        return User::factory()->admin()->create();
    }

    public function test_admin_can_list_users(): void
    {
        $this->travelTo('2026-06-29 14:31:00');

        $admin = $this->adminUser();
        $user = User::factory()->create([
            'name' => 'Project Creator',
            'last_login_at' => '2026-06-29 14:30:00',
        ]);
        Project::factory()->count(3)->for($user)->create();

        $this->actingAs($admin);

        Livewire::test(ListUsers::class)
            ->assertSuccessful()
            ->assertSee('Project Creator')
            ->assertSee('Jun 29 2026 14:30')
            ->assertSee('3');
    }

    public function test_admin_can_filter_users_by_one_or_more_permission_groups(): void
    {
        $admin = $this->adminUser();
        $manager = User::factory()->manager()->create();
        $standard = User::factory()->create();
        $group = PermissionGroup::create(['name' => 'Estimating', 'slug' => 'estimating']);
        $estimator = User::factory()->create(['permission_group_id' => $group->id]);
        $this->actingAs($admin);

        $component = Livewire::test(ListUsers::class)
            ->filterTable('permission_group_id', [$manager->permission_group_id])
            ->assertCanSeeTableRecords([$manager])
            ->assertCanNotSeeTableRecords([$admin, $standard, $estimator]);

        $component->filterTable('permission_group_id', [$manager->permission_group_id, $group->id])
            ->assertCanSeeTableRecords([$manager, $estimator])
            ->assertCanNotSeeTableRecords([$admin, $standard]);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$manager, $estimator])
            ->assertCanNotSeeTableRecords([$admin, $standard]);

        $component->filterTable('permission_group_id', [])
            ->assertCanSeeTableRecords([$admin, $manager, $standard, $estimator]);
    }

    public function test_users_table_shows_active_project_presence_state(): void
    {
        $this->travelTo('2026-07-09 12:00:00');

        $admin = $this->adminUser();
        $activeUser = User::factory()->create(['name' => 'Active Viewer']);
        $inactiveUser = User::factory()->create(['name' => 'Inactive Viewer']);
        $project = Project::factory()->create();

        ProjectPresence::create([
            'project_id' => $project->id,
            'user_id' => $activeUser->id,
            'last_seen_at' => now()->subSeconds(30),
        ]);

        ProjectPresence::create([
            'project_id' => $project->id,
            'user_id' => $inactiveUser->id,
            'last_seen_at' => now()->subMinutes(5),
        ]);

        $this->actingAs($admin);

        Livewire::test(ListUsers::class)
            ->assertTableColumnStateSet('active_project_presence', true, $activeUser)
            ->assertTableColumnStateSet('active_project_presence', false, $inactiveUser);
    }

    public function test_admin_can_render_create_user_page(): void
    {
        $admin = $this->adminUser();

        $this->actingAs($admin);

        Livewire::test(CreateUser::class)
            ->assertSuccessful();
    }

    public function test_admin_can_create_a_user(): void
    {
        $admin = $this->adminUser();

        $this->actingAs($admin);

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Jane Smith',
                'email' => 'jane@example.com',
                'business_units' => ['Lighting'],
                'password' => 'secret123',
                'password_confirmation' => 'secret123',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('users', [
            'name' => 'Jane Smith',
            'email' => 'jane@example.com',
        ]);

        $newUser = User::where('email', 'jane@example.com')->first();
        $this->assertNotNull($newUser->email_verified_at, 'email_verified_at should be set automatically');
    }

    public function test_create_user_requires_unique_email(): void
    {
        $admin = $this->adminUser();
        $existing = User::factory()->create(['email' => 'taken@example.com']);

        $this->actingAs($admin);

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Another User',
                'email' => 'taken@example.com',
                'password' => 'secret123',
                'password_confirmation' => 'secret123',
            ])
            ->call('create')
            ->assertHasFormErrors(['email']);
    }

    public function test_create_user_requires_matching_password_confirmation(): void
    {
        $admin = $this->adminUser();

        $this->actingAs($admin);

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Test User',
                'email' => 'test@example.com',
                'password' => 'secret123',
                'password_confirmation' => 'different',
            ])
            ->call('create')
            ->assertHasFormErrors(['password']);
    }

    public function test_admin_can_edit_a_user(): void
    {
        $admin = $this->adminUser();
        $user = User::factory()->create(['name' => 'Old Name']);

        $this->actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $user->id])
            ->fillForm(['name' => 'New Name'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'New Name',
        ]);
    }

    public function test_admin_can_update_user_password(): void
    {
        $admin = $this->adminUser();
        $user = User::factory()->create();

        $this->actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $user->id])
            ->fillForm([
                'password' => 'newpassword',
                'password_confirmation' => 'newpassword',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue(Hash::check('newpassword', $user->fresh()->password));
    }

    public function test_edit_does_not_change_password_when_left_blank(): void
    {
        $admin = $this->adminUser();
        $user = User::factory()->create();
        $originalHash = $user->password;

        $this->actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $user->id])
            ->assertFormSet(['password' => null, 'password_confirmation' => null])
            ->fillForm(['name' => 'Updated Name'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($originalHash, $user->fresh()->password);
    }

    public function test_admin_can_delete_a_user(): void
    {
        $admin = $this->adminUser();
        $user = User::factory()->create();

        $this->actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $user->id])
            ->callAction(DeleteAction::class);

        $this->assertModelMissing($user);
    }

    public function test_non_admin_group_member_cannot_delete_an_admin_even_with_delete_permission(): void
    {
        $admin = $this->adminUser();
        $managerGroup = PermissionGroup::where('slug', 'manager')->firstOrFail();
        $managerGroup->permissions()->syncWithoutDetaching(
            Permission::where('key', 'users.delete')->pluck('id'),
        );
        $manager = User::factory()->create(['permission_group_id' => $managerGroup->id]);

        $this->actingAs($manager);

        $this->assertFalse(UserResource::canDelete($admin));

        $this->expectException(AuthorizationException::class);
        $admin->delete();
    }

    public function test_final_admin_group_member_cannot_be_demoted_or_deleted(): void
    {
        $admin = $this->adminUser();
        $userGroup = PermissionGroup::where('slug', 'user')->firstOrFail();

        $this->actingAs($admin);
        $this->assertFalse(UserResource::canDelete($admin));

        try {
            $admin->update(['permission_group_id' => $userGroup->id]);
            $this->fail('The final Admin-group member was demoted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('permission_group_id', $exception->errors());
            $this->assertSame($admin->id, $admin->fresh()->id);
            $this->assertSame('admin', $admin->fresh()->permissionGroup->slug);
        }

        $this->expectException(ValidationException::class);
        $admin->delete();
    }

    public function test_admin_group_member_can_delete_another_admin_when_one_remains(): void
    {
        $actor = $this->adminUser();
        $otherAdmin = $this->adminUser();

        $this->actingAs($actor);

        $this->assertTrue(UserResource::canDelete($otherAdmin));
        $otherAdmin->delete();

        $this->assertModelMissing($otherAdmin);
        $this->assertModelExists($actor);
    }
}
