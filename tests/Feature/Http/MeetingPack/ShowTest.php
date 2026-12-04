<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ShowTest extends TestCase
{
    use RefreshDatabase;

    public function test_shows_basic_info_and_meta(): void
    {
        $creator = User::factory()->admin()->create(['name' => '作成した管理者']);
        $editor = User::factory()->admin()->create(['name' => '更新した管理者']);
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->published()->create([
            'name' => '本試験直前パック',
            'description' => '直前に相談したい方向け',
            'meeting_count' => 5,
            'price' => 12000,
            'stripe_price_id' => 'price_abc123',
            'sort_order' => 7,
            'created_by_user_id' => $creator->id,
            'updated_by_user_id' => $editor->id,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.meeting-packs.show', $pack));

        $response->assertOk();
        $response->assertViewIs('meeting-pack.management.show');
        $response->assertSeeInOrder(['本試験直前パック', '公開中']);
        $response->assertSee('直前に相談したい方向け');
        $response->assertSee('¥12,000');
        $response->assertSee('作成した管理者');
        $response->assertSee('更新した管理者');
        $response->assertSee('price_abc123');
    }

    public function test_shows_dynamic_generation_when_stripe_price_id_is_unset(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->create(['stripe_price_id' => null]);

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.show', $pack))
            ->assertSee('動的生成');
    }

    public function test_shows_no_purchase_message_when_there_is_no_purchase(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->create();

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.show', $pack))
            ->assertSee('この SKU の購入はまだありません。');
    }

    public function test_action_buttons_follow_the_status(): void
    {
        $admin = User::factory()->admin()->create();

        $draft = MeetingPack::factory()->draft()->create();
        $published = MeetingPack::factory()->published()->create();
        $archived = MeetingPack::factory()->archived()->create();

        $draftPage = $this->actingAs($admin)->get(route('admin.meeting-packs.show', $draft));
        $draftPage->assertSee(route('admin.meeting-packs.publish', $draft), false);
        $draftPage->assertDontSee(route('admin.meeting-packs.archive', $draft), false);
        $draftPage->assertDontSee(route('admin.meeting-packs.unarchive', $draft), false);

        $publishedPage = $this->actingAs($admin)->get(route('admin.meeting-packs.show', $published));
        $publishedPage->assertSee(route('admin.meeting-packs.archive', $published), false);
        $publishedPage->assertDontSee(route('admin.meeting-packs.publish', $published), false);
        $publishedPage->assertDontSee('action="'.route('admin.meeting-packs.destroy', $published).'"', false);

        $archivedPage = $this->actingAs($admin)->get(route('admin.meeting-packs.show', $archived));
        $archivedPage->assertSee(route('admin.meeting-packs.unarchive', $archived), false);
        $archivedPage->assertDontSee(route('admin.meeting-packs.publish', $archived), false);
    }

    public function test_unknown_id_returns_404_for_show_and_edit(): void
    {
        $admin = User::factory()->admin()->create();
        $id = (string) Str::ulid();

        $this->actingAs($admin)->get(route('admin.meeting-packs.show', $id))->assertNotFound();
        $this->actingAs($admin)->get(route('admin.meeting-packs.edit', $id))->assertNotFound();
    }
}
