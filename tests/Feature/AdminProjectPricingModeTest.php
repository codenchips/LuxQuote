<?php

namespace Tests\Feature;

use App\Enums\ProjectRevisionStatus;
use App\Filament\Resources\Projects\Pages\ViewProject;
use App\Models\Permission;
use App\Models\Project;
use App\Models\ProjectArea;
use App\Models\ProjectRevision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminProjectPricingModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_pricing_mode_groups_skus_and_updates_only_the_viewed_revision(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create();
        $firstArea = $project->activeRevision->areas()->first();
        $secondArea = ProjectArea::create(['project_id' => $project->id, 'project_revision_id' => $project->active_revision_id, 'name' => 'Upper floor', 'sort_order' => 1]);
        $first = $firstArea->lines()->create(['code' => 'ABC-1', 'description' => 'Light', 'qty' => 2, 'unit_price' => 10, 'approved' => true]);
        $second = $secondArea->lines()->create(['code' => 'abc-1', 'description' => 'Light', 'qty' => 3, 'unit_price' => 20]);
        $other = $secondArea->lines()->create(['code' => 'OTHER', 'description' => 'Other light', 'qty' => 4, 'unit_price' => 30]);
        $revision = ProjectRevision::create(['project_id' => $project->id, 'revision_number' => 2, 'created_by' => $user->id]);
        $oldArea = ProjectArea::create(['project_id' => $project->id, 'project_revision_id' => $revision->id, 'name' => 'Other revision', 'sort_order' => 0]);
        $oldLine = $oldArea->lines()->create(['code' => 'ABC-1', 'description' => 'Light', 'qty' => 1, 'unit_price' => 40]);

        $component = Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('togglePricingMode')->assertSet('pricingMode', true)
            ->assertSee('Mixed')->assertSee('Light')
            ->call('updatePricingGroup', $first->id, '12.50');

        $this->assertSame('12.50', $first->fresh()->unit_price);
        $this->assertSame('12.50', $second->fresh()->unit_price);
        $this->assertFalse($first->fresh()->approved);
        $this->assertSame(2, $first->fresh()->qty);
        $this->assertSame(3, $second->fresh()->qty);
        $this->assertSame('30.00', $other->fresh()->unit_price);
        $this->assertSame('40.00', $oldLine->fresh()->unit_price);
        $component->call('togglePricingMode')->assertSet('pricingMode', false);
    }

    public function test_blank_codes_are_not_grouped_together(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create();
        $area = $project->activeRevision->areas()->first();
        $first = $area->lines()->create(['description' => 'First', 'qty' => 1, 'unit_price' => 10]);
        $second = $area->lines()->create(['description' => 'Second', 'qty' => 1, 'unit_price' => 20]);

        Livewire::test(ViewProject::class, ['record' => $project->id])->call('updatePricingGroup', $first->id, 25);

        $this->assertSame('25.00', $first->fresh()->unit_price);
        $this->assertSame('20.00', $second->fresh()->unit_price);
    }

    public function test_pricing_mode_requires_price_visibility_and_price_updates_require_edit_permission(): void
    {
        $user = User::factory()->manager()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create();
        $line = $project->activeRevision->areas()->first()->lines()->create(['code' => 'SECURE', 'qty' => 1, 'unit_price' => 10]);
        $user->permissionGroup->permissions()->detach(Permission::where('key', 'pricing.update')->value('id'));
        $user->unsetRelation('permissionGroup');

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->assertActionVisible('togglePricingMode')->assertSee('Pricing mode')
            ->call('togglePricingMode')->assertSee('SECURE')
            ->call('updatePricingGroup', $line->id, 25)->assertForbidden();
        $this->assertSame('10.00', $line->fresh()->unit_price);

        $user->permissionGroup->permissions()->detach(Permission::where('key', 'pricing.view')->value('id'));
        $user->unsetRelation('permissionGroup');
        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->assertActionHidden('togglePricingMode')
            ->assertDontSee('Pricing mode')
            ->call('togglePricingMode')->assertForbidden();
    }

    public function test_approved_revision_cannot_be_edited_in_pricing_mode(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create();
        $line = $project->activeRevision->areas()->first()->lines()->create(['code' => 'LOCKED', 'qty' => 1, 'unit_price' => 10]);
        $project->activeRevision->update(['status' => ProjectRevisionStatus::Approved]);

        Livewire::test(ViewProject::class, ['record' => $project->id])->call('updatePricingGroup', $line->id, 25);
        $this->assertSame('10.00', $line->fresh()->unit_price);
    }

    public function test_pricing_group_rejects_lines_from_another_project(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create();
        $otherProject = Project::factory()->for($user)->create();
        $line = $otherProject->activeRevision->areas()->first()->lines()->create(['code' => 'OTHER', 'qty' => 1, 'unit_price' => 10]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('updatePricingGroup', $line->id, 25)->assertNotFound();

        $this->assertSame('10.00', $line->fresh()->unit_price);
    }

    public function test_pricing_mode_shows_mixed_calculated_prices_when_cover_differs(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create(['has_cover' => true, 'cover_direction' => 'added']);
        $area = $project->activeRevision->areas()->first();
        $area->lines()->create(['code' => 'COVERED', 'description' => 'Covered light', 'qty' => 1, 'unit_price' => 10, 'cover_1' => 5]);
        $area->lines()->create(['code' => 'COVERED', 'description' => 'Covered light', 'qty' => 1, 'unit_price' => 10, 'cover_1' => 10]);

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('togglePricingMode')
            ->assertSee('Net price')->assertSee('Total price')->assertSee('Mixed');
    }
}
