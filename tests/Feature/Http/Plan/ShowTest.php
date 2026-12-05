<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShowTest extends TestCase
{
    use RefreshDatabase;

    public function test_shows_basic_info_and_meta_info(): void
    {
        $creator = User::factory()->admin()->create(['name' => '作成者A']);
        $updater = User::factory()->admin()->create(['name' => '更新者B']);
        $plan = Plan::factory()->published()->create([
            'name' => '詳細確認プラン',
            'description' => '説明の文章',
            'duration_days' => 90,
            'default_meeting_quota' => 6,
            'created_by_user_id' => $creator->id,
            'updated_by_user_id' => $updater->id,
        ]);

        $response = $this->actingAs($creator)->get(route('admin.plans.show', $plan));

        $response->assertOk();
        $response->assertViewIs('plan.management.show');
        $response->assertSee('詳細確認プラン');
        $response->assertSee('説明の文章');
        $response->assertSee('作成者A');
        $response->assertSee('更新者B');
    }

    public function test_lists_all_users_without_pagination_for_any_user_status(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create();
        $users = User::factory()->inProgress()->count(21)->create(['plan_id' => $plan->id]);
        $graduated = User::factory()->graduated()->create(['plan_id' => $plan->id]);
        $withdrawn = User::factory()->withdrawn()->create(['plan_id' => $plan->id]);
        $invited = User::factory()->invited()->create(['plan_id' => $plan->id]);
        $otherPlanUser = User::factory()->inProgress()->create(['plan_id' => Plan::factory()->published()->create()->id]);

        $response = $this->actingAs($admin)->get(route('admin.plans.show', $plan));

        $this->assertCount(24, $response->viewData('plan')->users);
        foreach ([$users->first(), $users->last(), $graduated, $withdrawn, $invited] as $user) {
            $response->assertSee($user->email);
        }
        $response->assertDontSee($otherPlanUser->email);
        $response->assertDontSee('page=2', false);
    }

    public function test_shows_empty_message_when_no_users(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();

        $this->actingAs($admin)->get(route('admin.plans.show', $plan))
            ->assertOk()
            ->assertSee('このプランを受講中のユーザーはまだいません。');
    }

    public function test_transition_buttons_depend_on_status(): void
    {
        $admin = User::factory()->admin()->create();
        $draft = Plan::factory()->draft()->create();
        $published = Plan::factory()->published()->create();
        $archived = Plan::factory()->archived()->create();

        $this->actingAs($admin)->get(route('admin.plans.show', $draft))
            ->assertSee(route('admin.plans.publish', $draft), false)
            ->assertDontSee(route('admin.plans.archive', $draft), false)
            ->assertDontSee(route('admin.plans.unarchive', $draft), false);

        $this->actingAs($admin)->get(route('admin.plans.show', $published))
            ->assertSee(route('admin.plans.archive', $published), false)
            ->assertDontSee(route('admin.plans.publish', $published), false)
            ->assertDontSee(route('admin.plans.unarchive', $published), false);

        $this->actingAs($admin)->get(route('admin.plans.show', $archived))
            ->assertSee(route('admin.plans.unarchive', $archived), false)
            ->assertDontSee(route('admin.plans.publish', $archived), false)
            ->assertDontSee(route('admin.plans.archive', $archived), false);
    }
}
