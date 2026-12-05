<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_publish_moves_draft_to_published(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();

        $this->actingAs($admin)->post(route('admin.plans.publish', $plan))
            ->assertRedirect(route('admin.plans.show', $plan))
            ->assertSessionHas('success');

        $this->assertSame(PlanStatus::Published, $plan->fresh()->status);
        $this->assertSame($admin->id, $plan->fresh()->updated_by_user_id);
    }

    public function test_archive_moves_published_to_archived(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create();

        $this->actingAs($admin)->post(route('admin.plans.archive', $plan))
            ->assertRedirect(route('admin.plans.show', $plan));

        $this->assertSame(PlanStatus::Archived, $plan->fresh()->status);
    }

    public function test_unarchive_moves_archived_back_to_draft(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->archived()->create();

        $this->actingAs($admin)->post(route('admin.plans.unarchive', $plan))
            ->assertRedirect(route('admin.plans.show', $plan));

        $this->assertSame(PlanStatus::Draft, $plan->fresh()->status);
    }

    /**
     * 不正な遷移。[開始状態, ルート名, 画面に出るメッセージ]
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function invalidTransitions(): array
    {
        return [
            '下書きをアーカイブ' => ['draft', 'archive', '公開中のプランだけアーカイブできます'],
            '公開中を公開' => ['published', 'publish', '下書きのプランだけ公開できます'],
            '公開中のアーカイブ解除' => ['published', 'unarchive', 'アーカイブ済みのプランだけ下書きへ戻せます'],
            'アーカイブを公開' => ['archived', 'publish', '下書きのプランだけ公開できます'],
            'アーカイブを再アーカイブ' => ['archived', 'archive', '公開中のプランだけアーカイブできます'],
            '下書きのアーカイブ解除' => ['draft', 'unarchive', 'アーカイブ済みのプランだけ下書きへ戻せます'],
        ];
    }

    /**
     * @dataProvider invalidTransitions
     */
    public function test_invalid_transition_keeps_status_and_shows_reason(string $from, string $action, string $message): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->create(['status' => $from]);
        $show = route('admin.plans.show', $plan);

        $this->actingAs($admin)->from($show)->post(route("admin.plans.{$action}", $plan))
            ->assertRedirect($show)
            ->assertSessionHas('error', fn (string $e) => str_contains($e, $message));

        $this->assertSame($from, $plan->fresh()->status->value);
        $this->actingAs($admin)->get($show)->assertSee($message);
    }

    public function test_invalid_transition_returns_409_for_json(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();

        $this->actingAs($admin)->postJson(route('admin.plans.archive', $plan))->assertStatus(409);
    }

    public function test_only_published_plans_are_offered_on_invite_and_archive_keeps_existing_users(): void
    {
        $admin = User::factory()->admin()->create();
        $published = Plan::factory()->published()->create(['name' => '選べるプラン']);
        $draft = Plan::factory()->draft()->create();
        $archived = Plan::factory()->published()->create(['name' => '終売プラン']);
        $user = User::factory()->inProgress()->withPlan($archived)->create();

        $this->actingAs($admin)->post(route('admin.plans.archive', $archived))->assertSessionHasNoErrors();

        $offered = $this->actingAs($admin)->get(route('admin.users.index'))->viewData('inviteFormPlans')->pluck('id')->all();

        $this->assertContains($published->id, $offered);
        $this->assertNotContains($draft->id, $offered);
        $this->assertNotContains($archived->id, $offered);
        $this->assertSame($archived->id, $user->fresh()->plan_id);
    }
}
