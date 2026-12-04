<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_publish_draft(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->draft()->create();

        $this->actingAs($admin)->post(route('admin.meeting-packs.publish', $pack))
            ->assertRedirect(route('admin.meeting-packs.show', $pack))
            ->assertSessionHas('success');

        $this->assertSame(MeetingPackStatus::Published, $pack->fresh()->status);
        $this->assertSame($admin->id, $pack->fresh()->updated_by_user_id);
    }

    public function test_archive_published(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->published()->create();

        $this->actingAs($admin)->post(route('admin.meeting-packs.archive', $pack))
            ->assertRedirect(route('admin.meeting-packs.show', $pack));

        $this->assertSame(MeetingPackStatus::Archived, $pack->fresh()->status);
    }

    public function test_unarchive_returns_to_draft(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->archived()->create();

        $this->actingAs($admin)->post(route('admin.meeting-packs.unarchive', $pack))
            ->assertRedirect(route('admin.meeting-packs.show', $pack));

        $this->assertSame(MeetingPackStatus::Draft, $pack->fresh()->status);
    }

    /**
     * 許可されない 6 通り。[遷移, 開始状態, 期待するメッセージの一部]
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function invalidTransitions(): array
    {
        return [
            'publish from published' => ['publish', 'published', '下書きの面談パックだけ公開できます'],
            'publish from archived' => ['publish', 'archived', '下書きの面談パックだけ公開できます'],
            'archive from draft' => ['archive', 'draft', '公開中の面談パックだけアーカイブできます'],
            'archive from archived' => ['archive', 'archived', '公開中の面談パックだけアーカイブできます'],
            'unarchive from draft' => ['unarchive', 'draft', 'アーカイブ済みの面談パックだけ下書きへ戻せます'],
            'unarchive from published' => ['unarchive', 'published', 'アーカイブ済みの面談パックだけ下書きへ戻せます'],
        ];
    }

    /**
     * @dataProvider invalidTransitions
     */
    public function test_invalid_transition_keeps_status_and_shows_reason_on_original_page(string $action, string $from, string $message): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->create(['status' => $from]);
        $show = route('admin.meeting-packs.show', $pack);

        $this->actingAs($admin)->from($show)
            ->post(route("admin.meeting-packs.{$action}", $pack))
            ->assertRedirect($show)
            ->assertSessionHas('error', fn (string $e) => str_contains($e, $message));

        $this->assertSame($from, $pack->fresh()->status->value);
    }

    public function test_invalid_transition_message_is_visible_on_the_page(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->draft()->create();
        $show = route('admin.meeting-packs.show', $pack);

        $this->actingAs($admin)->from($show)->post(route('admin.meeting-packs.archive', $pack));

        $this->actingAs($admin)->get($show)->assertSee('公開中の面談パックだけアーカイブできます');
    }

    public function test_invalid_transition_returns_409_for_json(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->draft()->create();

        $this->actingAs($admin)->postJson(route('admin.meeting-packs.archive', $pack))->assertStatus(409);
    }
}
