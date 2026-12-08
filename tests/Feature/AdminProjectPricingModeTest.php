<?php

namespace Tests\Feature;

use App\Enums\ProjectRevisionStatus;
use App\Filament\Resources\Projects\Pages\ViewProject;
use App\Models\Permission;
use App\Models\Product;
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

    public function test_pricing_cover_edits_apply_to_the_sku_and_ref_group(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create(['has_cover' => true]);
        $area = $project->activeRevision->areas()->first();
        $first = $area->lines()->create(['code' => 'SKU', 'ref' => 'A', 'qty' => 2, 'cover_1' => 5, 'approved' => true]);
        $second = $area->lines()->create(['code' => 'sku', 'ref' => 'A', 'qty' => 3, 'cover_1' => 7]);
        $differentRef = $area->lines()->create(['code' => 'SKU', 'ref' => 'B', 'qty' => 4, 'cover_1' => 8]);
        $component = Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('togglePricingMode')->assertSeeHtml('colspan="3" scope="colgroup"')->assertSee('Mixed')
            ->assertSeeHtml('placeholder="C2"')->assertSeeHtml('placeholder="C3"')
            ->call('updatePricingCover', $first->id, 'cover_1', '10');

        $this->assertSame('10.00', $first->fresh()->cover_1);
        $this->assertSame('10.00', $second->fresh()->cover_1);
        $this->assertSame('8.00', $differentRef->fresh()->cover_1);
        $this->assertFalse($first->fresh()->approved);
        $this->assertSame(2, $first->fresh()->qty);
        $component->call('updatePricingCover', $first->id, 'cover_1', '')->assertSeeHtml('placeholder="C1"');
        $this->assertNull($first->fresh()->cover_1);
        $this->assertNull($second->fresh()->cover_1);
        $component->call('updatePricingCover', $first->id, 'cover_2', '2.5')->assertNotified('Enter a whole number from 0 to 999');
        $this->assertNull($first->fresh()->cover_2);
    }

    public function test_pricing_cover_requires_cover_permission_and_respects_approved_revision(): void
    {
        $user = User::factory()->manager()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create(['has_cover' => true]);
        $line = $project->activeRevision->areas()->first()->lines()->create(['code' => 'SKU', 'qty' => 1, 'cover_1' => 5]);
        $user->permissionGroup->permissions()->detach(Permission::where('key', 'cover.update')->value('id'));
        $user->unsetRelation('permissionGroup');

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('togglePricingMode')->call('updatePricingCover', $line->id, 'cover_1', 10)->assertForbidden();
        $this->assertSame('5.00', $line->fresh()->cover_1);

        $user->permissionGroup->permissions()->attach(Permission::where('key', 'cover.update')->value('id'));
        $user->unsetRelation('permissionGroup');
        $project->activeRevision->update(['status' => ProjectRevisionStatus::Approved]);
        Livewire::test(ViewProject::class, ['record' => $project->id])->call('updatePricingCover', $line->id, 'cover_1', 10);
        $this->assertSame('5.00', $line->fresh()->cover_1);
    }

    public function test_pricing_mode_displays_current_catalogue_rrp_for_each_sku(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create();
        $area = $project->activeRevision->areas()->first();
        Product::factory()->create(['sku' => 'MATCHED', 'price' => 123.45]);
        Product::factory()->create(['sku' => 'UNPRICED', 'price' => null]);
        Product::factory()->create(['sku' => 'FREE', 'price' => 0]);
        $matched = $area->lines()->create(['code' => 'matched', 'ref' => 'A', 'qty' => 1, 'unit_price' => 10]);
        $sameSku = $area->lines()->create(['code' => 'MATCHED', 'ref' => 'B', 'qty' => 1, 'unit_price' => 10]);
        $unpriced = $area->lines()->create(['code' => 'UNPRICED', 'qty' => 1]);
        $missing = $area->lines()->create(['code' => 'MISSING', 'qty' => 1]);
        $free = $area->lines()->create(['code' => 'FREE', 'qty' => 1]);

        $component = Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('togglePricingMode')->assertSee('RRP')->assertSee('123.45');
        $rrps = $component->instance()->getPricingRrpByLineId();
        $this->assertSame('123.45', $rrps[$matched->id]);
        $this->assertSame('123.45', $rrps[$sameSku->id]);
        $this->assertNull($rrps[$unpriced->id]);
        $this->assertNull($rrps[$missing->id]);
        $this->assertSame('0.00', $rrps[$free->id]);
    }

    public function test_area_headings_sort_only_the_selected_area_without_changing_saved_order(): void
    {
        $user = User::factory()->technical()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create();
        $area = $project->activeRevision->areas()->first();
        $otherArea = ProjectArea::create(['project_id' => $project->id, 'project_revision_id' => $project->active_revision_id, 'name' => 'Other area', 'sort_order' => 1]);
        $z = $area->lines()->create(['code' => 'Z10', 'description' => 'Alpha', 'qty' => 1, 'sort_order' => 0]);
        $a = $area->lines()->create(['code' => 'A2', 'description' => 'Zulu', 'qty' => 1, 'sort_order' => 1]);
        $otherArea->lines()->create(['code' => 'Z99', 'description' => 'Other', 'qty' => 1]);

        $component = Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('toggleAreaLineSort', $area->id, 'code');
        $sortedArea = $component->instance()->getAreas()->firstWhere('id', $area->id);
        $this->assertSame([$a->id, $z->id], $component->instance()->sortedAreaLines($sortedArea)->values()->modelKeys());
        $this->assertArrayNotHasKey($otherArea->id, $component->instance()->areaLineSorts);

        $component->call('toggleAreaLineSort', $area->id, 'code');
        $this->assertSame([$z->id, $a->id], $component->instance()->sortedAreaLines($sortedArea)->values()->modelKeys());
        $component->call('toggleAreaLineSort', $area->id, 'description');
        $this->assertSame([$z->id, $a->id], $component->instance()->sortedAreaLines($sortedArea)->values()->modelKeys());
        $component->call('toggleAreaLineSort', $area->id, 'description')->call('toggleAreaLineSort', $area->id, 'description');
        $this->assertArrayNotHasKey($area->id, $component->instance()->areaLineSorts);
        $this->assertSame(0, $z->fresh()->sort_order);
        $this->assertSame(1, $a->fresh()->sort_order);
    }

    public function test_pricing_headings_sort_grouped_rows_and_return_to_saved_order(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create();
        $area = $project->activeRevision->areas()->first();
        $area->lines()->create(['code' => 'Z10', 'ref' => 'A', 'description' => 'Alpha', 'qty' => 1, 'sort_order' => 0]);
        $area->lines()->create(['code' => 'A2', 'ref' => 'B', 'description' => 'Zulu', 'qty' => 1, 'sort_order' => 1]);

        $component = Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('togglePricingMode')->call('togglePricingSort', 'code');
        $this->assertSame(['A2', 'Z10'], $component->instance()->getPricingGroups()->map(fn ($lines) => $lines->first()->code)->values()->all());
        $component->call('togglePricingSort', 'code');
        $this->assertSame(['Z10', 'A2'], $component->instance()->getPricingGroups()->map(fn ($lines) => $lines->first()->code)->values()->all());
        $component->call('togglePricingSort', 'description');
        $this->assertSame(['Z10', 'A2'], $component->instance()->getPricingGroups()->map(fn ($lines) => $lines->first()->code)->values()->all());
        $component->call('togglePricingSort', 'description')->call('togglePricingSort', 'description')->assertSet('pricingSortField', null);
    }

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

    public function test_ref_edit_regroups_matching_sku_lines_without_changing_quantities(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create();
        $area = $project->activeRevision->areas()->first();
        $first = $area->lines()->create(['code' => 'SKU', 'ref' => 'A', 'qty' => 2, 'unit_price' => 10]);
        $second = $area->lines()->create(['code' => 'SKU', 'ref' => 'a', 'qty' => 3, 'unit_price' => 10]);
        $third = $area->lines()->create(['code' => 'SKU', 'ref' => 'B', 'qty' => 4, 'unit_price' => 10]);
        $blank = $area->lines()->create(['code' => 'SKU', 'ref' => null, 'qty' => 5, 'unit_price' => 10]);

        $component = Livewire::test(ViewProject::class, ['record' => $project->id])->call('togglePricingMode');
        $this->assertCount(3, $component->instance()->getPricingGroups());
        $component->call('updatePricingRef', $first->id, 'b');

        $this->assertSame('B', $first->fresh()->ref);
        $this->assertSame('B', $second->fresh()->ref);
        $this->assertSame('B', $third->fresh()->ref);
        $this->assertNull($blank->fresh()->ref);
        $groups = $component->instance()->getPricingGroups();
        $this->assertCount(2, $groups);
        $this->assertSame(9, $groups->first()->sum('qty'));

        $component->call('updatePricingGroup', $first->id, 15);
        $this->assertSame('15.00', $blank->fresh()->unit_price);
    }

    public function test_ref_cannot_be_assigned_to_a_different_sku_but_blank_refs_are_allowed(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create();
        $area = $project->activeRevision->areas()->first();
        $first = $area->lines()->create(['code' => 'FIRST', 'ref' => 'A', 'qty' => 1]);
        $second = $area->lines()->create(['code' => 'SECOND', 'ref' => 'B', 'qty' => 1]);

        $component = Livewire::test(ViewProject::class, ['record' => $project->id]);
        $component->call('updatePricingRef', $first->id, 'b')->assertNotified('Ref already in use');
        $this->assertSame('A', $first->fresh()->ref);
        $component->call('updatePricingRef', $first->id, '');
        $component->call('updatePricingRef', $second->id, '');
        $this->assertNull($first->fresh()->ref);
        $this->assertNull($second->fresh()->ref);
    }

    public function test_pricing_ref_edit_requires_line_permission(): void
    {
        $user = User::factory()->manager()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create();
        $line = $project->activeRevision->areas()->first()->lines()->create(['code' => 'SKU', 'ref' => 'A', 'qty' => 1]);
        $user->permissionGroup->permissions()->detach(Permission::where('key', 'projects.update-lines')->value('id'));
        $user->unsetRelation('permissionGroup');

        Livewire::test(ViewProject::class, ['record' => $project->id])->call('updatePricingRef', $line->id, 'B')->assertForbidden();
        $this->assertSame('A', $line->fresh()->ref);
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

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->set('pricingMode', true)->assertDontSee('RRP')
            ->call('getPricingRrpByLineId')->assertForbidden();
    }

    public function test_approved_revision_cannot_be_edited_in_pricing_mode(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $project = Project::factory()->for($user)->create();
        $line = $project->activeRevision->areas()->first()->lines()->create(['code' => 'LOCKED', 'qty' => 1, 'unit_price' => 10]);
        $project->activeRevision->update(['status' => ProjectRevisionStatus::Approved]);

        Livewire::test(ViewProject::class, ['record' => $project->id])->call('updatePricingGroup', $line->id, 25)->call('updatePricingRef', $line->id, 'A');
        $this->assertSame('10.00', $line->fresh()->unit_price);
        $this->assertNull($line->fresh()->ref);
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

        Livewire::test(ViewProject::class, ['record' => $project->id])
            ->call('updatePricingRef', $line->id, 'A')->assertNotFound();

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
