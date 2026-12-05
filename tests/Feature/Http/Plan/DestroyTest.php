<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Models\Plan;
use App\Models\User;
use App\Models\UserPlanLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DestroyTest extends TestCase
{
    use RefreshDatabase;

    public function test_deletes_draft_without_users(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create(['name' => '消す下書き']);

        $this->actingAs($admin)->delete(route('admin.plans.destroy', $plan))
            ->assertRedirect(route('admin.plans.index'))
            ->assertSessionHas('success');

        $this->assertModelMissing($plan);
        $this->actingAs($admin)->get(route('admin.plans.index'))->assertDontSee('消す下書き');
    }

    /**
     * 受講者がいなくても削除できない状態。[状態, 画面に出るメッセージ]
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function notDeletableStatuses(): array
    {
        return [
            '公開中' => ['published', '公開中のプランは削除できません'],
            'アーカイブ' => ['archived', 'アーカイブ済みのプランは削除できません'],
        ];
    }

    /**
     * @dataProvider notDeletableStatuses
     */
    public function test_cannot_delete_published_or_archived_even_without_users(string $status, string $message): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->create(['status' => $status]);
        $show = route('admin.plans.show', $plan);

        $this->actingAs($admin)->from($show)->delete(route('admin.plans.destroy', $plan))
            ->assertRedirect($show)
            ->assertSessionHas('error', fn (string $e) => str_contains($e, $message));

        $this->assertModelExists($plan);
        $this->actingAs($admin)->get($show)->assertSee($message);
    }

    public function test_cannot_delete_draft_with_users_of_any_status(): void
    {
        $admin = User::factory()->admin()->create();

        foreach (['inProgress', 'graduated', 'withdrawn', 'invited'] as $state) {
            $plan = Plan::factory()->draft()->create();
            User::factory()->{$state}()->create(['plan_id' => $plan->id]);
            $show = route('admin.plans.show', $plan);

            $this->actingAs($admin)->from($show)->delete(route('admin.plans.destroy', $plan))
                ->assertRedirect($show)
                ->assertSessionHas('error', fn (string $e) => str_contains($e, '受講者が紐づいているプランは削除できません'));

            $this->assertModelExists($plan);
        }
    }

    public function test_cannot_delete_draft_with_plan_logs_and_does_not_return_500(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();
        UserPlanLog::factory()->create(['plan_id' => $plan->id]);
        $show = route('admin.plans.show', $plan);

        $this->actingAs($admin)->from($show)->delete(route('admin.plans.destroy', $plan))
            ->assertRedirect($show)
            ->assertSessionHas('error', fn (string $e) => str_contains($e, 'プラン履歴が残っているプランは削除できません'));

        $this->assertModelExists($plan);
        $this->assertSame(1, UserPlanLog::query()->where('plan_id', $plan->id)->count());
    }

    public function test_not_deletable_returns_409_for_json_not_500(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create();

        $this->actingAs($admin)->deleteJson(route('admin.plans.destroy', $plan))->assertStatus(409);
    }
}
