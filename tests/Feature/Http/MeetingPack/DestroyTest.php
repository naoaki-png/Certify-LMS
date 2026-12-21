<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\Services\MeetingPackPurchaseChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DestroyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 購入履歴の有無を、差し替え可能な判定クラスで切り替える。
     */
    private function fakePurchases(bool $has): void
    {
        $this->mock(MeetingPackPurchaseChecker::class)
            ->shouldReceive('hasPurchases')
            ->andReturn($has);
    }

    public function test_deletes_draft_without_purchases(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->draft()->create(['name' => '消す下書き']);

        $this->actingAs($admin)->delete(route('admin.meeting-packs.destroy', $pack))
            ->assertRedirect(route('admin.meeting-packs.index'))
            ->assertSessionHas('success');

        $this->assertModelMissing($pack);
        $this->actingAs($admin)->get(route('admin.meeting-packs.index'))->assertDontSee('消す下書き');
    }

    public function test_deletes_archived_without_purchases(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->archived()->create();

        $this->actingAs($admin)->delete(route('admin.meeting-packs.destroy', $pack))
            ->assertRedirect(route('admin.meeting-packs.index'));

        $this->assertModelMissing($pack);
    }

    public function test_cannot_delete_published_and_reason_is_shown(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->published()->create();
        $show = route('admin.meeting-packs.show', $pack);

        $this->actingAs($admin)->from($show)->delete(route('admin.meeting-packs.destroy', $pack))
            ->assertRedirect($show)
            ->assertSessionHas('error', fn (string $e) => str_contains($e, '公開中の面談パックは削除できません'));

        $this->assertModelExists($pack);
        $this->actingAs($admin)->get($show)->assertSee('公開中の面談パックは削除できません');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function deletableStatuses(): array
    {
        return ['draft' => ['draft'], 'archived' => ['archived']];
    }

    /**
     * @dataProvider deletableStatuses
     */
    public function test_cannot_delete_pack_with_purchases_even_if_draft_or_archived(string $status): void
    {
        $this->fakePurchases(true);
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->create(['status' => $status]);
        $show = route('admin.meeting-packs.show', $pack);

        $this->actingAs($admin)->from($show)->delete(route('admin.meeting-packs.destroy', $pack))
            ->assertRedirect($show)
            ->assertSessionHas('error', fn (string $e) => str_contains($e, '購入履歴がある面談パックは削除できません'));

        $this->assertModelExists($pack);
    }

    public function test_purchase_guard_returns_409_for_json_not_500(): void
    {
        $this->fakePurchases(true);
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->archived()->create();

        $this->actingAs($admin)->deleteJson(route('admin.meeting-packs.destroy', $pack))->assertStatus(409);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function paymentStatuses(): array
    {
        return ['pending' => ['pending'], 'succeeded' => ['succeeded'], 'failed' => ['failed']];
    }

    /**
     * @dataProvider paymentStatuses
     */
    public function test_cannot_delete_pack_with_real_payment(string $status): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->archived()->create();
        Payment::factory()->forPack($pack)->{$status}()->create();

        $this->actingAs($admin)->deleteJson(route('admin.meeting-packs.destroy', $pack))->assertStatus(409);

        $this->assertModelExists($pack);
    }

    public function test_checker_returns_false_without_payments(): void
    {
        $pack = MeetingPack::factory()->create();

        $this->assertFalse((new MeetingPackPurchaseChecker)->hasPurchases($pack));
    }
}
