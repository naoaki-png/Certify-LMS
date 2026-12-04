<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpdateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function validInput(array $overrides = []): array
    {
        return array_merge([
            'name' => '更新後の名前',
            'description' => '更新後の説明',
            'meeting_count' => 10,
            'price' => 21000,
            'stripe_price_id' => 'price_new',
            'sort_order' => 5,
        ], $overrides);
    }

    public function test_edit_form_is_shown_with_current_values(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->create(['name' => '編集前の名前']);

        $this->actingAs($admin)->get(route('admin.meeting-packs.edit', $pack))
            ->assertOk()
            ->assertViewIs('meeting-pack.management.edit')
            ->assertSee('編集前の名前');
    }

    public function test_admin_updates_fields_without_changing_status_and_records_editor(): void
    {
        $creator = User::factory()->admin()->create();
        $editor = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->draft()->create([
            'created_by_user_id' => $creator->id,
            'updated_by_user_id' => $creator->id,
        ]);

        $response = $this->actingAs($editor)->patch(
            route('admin.meeting-packs.update', $pack),
            $this->validInput(['status' => 'published']),
        );

        $response->assertRedirect(route('admin.meeting-packs.show', $pack));
        $response->assertSessionHas('success');
        $fresh = $pack->fresh();
        $this->assertSame('更新後の名前', $fresh->name);
        $this->assertSame(10, $fresh->meeting_count);
        $this->assertSame(21000, $fresh->price);
        $this->assertSame('price_new', $fresh->stripe_price_id);
        $this->assertSame(5, $fresh->sort_order);
        $this->assertSame(MeetingPackStatus::Draft, $fresh->status);
        $this->assertSame($creator->id, $fresh->created_by_user_id);
        $this->assertSame($editor->id, $fresh->updated_by_user_id);
    }

    public function test_empty_name_returns_to_edit_form_with_errors_and_input(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->create(['name' => '変更前']);

        $response = $this->actingAs($admin)
            ->from(route('admin.meeting-packs.edit', $pack))
            ->patch(route('admin.meeting-packs.update', $pack), $this->validInput(['name' => '']));

        $response->assertRedirect(route('admin.meeting-packs.edit', $pack));
        $response->assertSessionHasErrors('name');
        $response->assertSessionHasInput('description', '更新後の説明');
        $this->assertSame('変更前', $pack->fresh()->name);
    }

    public function test_count_and_price_of_published_pack_can_be_edited(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->published()->create(['meeting_count' => 5, 'price' => 12000]);

        $this->actingAs($admin)
            ->patch(route('admin.meeting-packs.update', $pack), $this->validInput(['meeting_count' => 6, 'price' => 14000]))
            ->assertRedirect(route('admin.meeting-packs.show', $pack));

        $fresh = $pack->fresh();
        $this->assertSame(6, $fresh->meeting_count);
        $this->assertSame(14000, $fresh->price);
        $this->assertSame(MeetingPackStatus::Published, $fresh->status);
    }

    public function test_validation_boundaries_apply_on_update_too(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->create();
        $update = fn (array $o) => $this->actingAs($admin)
            ->patch(route('admin.meeting-packs.update', $pack), $this->validInput($o));

        $update(['price' => 0, 'sort_order' => 4294967295, 'meeting_count' => 100])->assertSessionHasNoErrors();
        $update(['price' => 1000001])->assertSessionHasErrors('price');
        $update(['meeting_count' => 101])->assertSessionHasErrors('meeting_count');
        $update(['sort_order' => 4294967296])->assertSessionHasErrors('sort_order');
        $update(['name' => str_repeat('あ', 101)])->assertSessionHasErrors('name');
    }
}
