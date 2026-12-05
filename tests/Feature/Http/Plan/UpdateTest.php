<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Enums\PlanStatus;
use App\Models\Plan;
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
    private function valid(array $overrides = []): array
    {
        return array_merge([
            'name' => '更新後のプラン',
            'description' => '更新後の説明',
            'duration_days' => 60,
            'default_meeting_quota' => 8,
            'sort_order' => 3,
        ], $overrides);
    }

    public function test_updates_fields_keeps_status_and_changes_updater(): void
    {
        $creator = User::factory()->admin()->create();
        $editor = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create(['created_by_user_id' => $creator->id, 'updated_by_user_id' => $creator->id]);

        $this->actingAs($editor)->put(route('admin.plans.update', $plan), $this->valid())
            ->assertRedirect(route('admin.plans.show', $plan))
            ->assertSessionHas('success');

        $fresh = $plan->fresh();
        $this->assertSame('更新後のプラン', $fresh->name);
        $this->assertSame(60, $fresh->duration_days);
        $this->assertSame(8, $fresh->default_meeting_quota);
        $this->assertSame(3, $fresh->sort_order);
        $this->assertSame(PlanStatus::Published, $fresh->status);
        $this->assertSame($creator->id, $fresh->created_by_user_id);
        $this->assertSame($editor->id, $fresh->updated_by_user_id);
    }

    public function test_status_in_request_is_ignored(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();

        $this->actingAs($admin)->put(route('admin.plans.update', $plan), $this->valid(['status' => 'published']))
            ->assertSessionHasNoErrors();

        $this->assertSame(PlanStatus::Draft, $plan->fresh()->status);
    }

    public function test_empty_name_returns_to_edit_form_with_errors_and_input(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create(['name' => '元の名前']);
        $edit = route('admin.plans.edit', $plan);

        $this->actingAs($admin)->from($edit)->put(route('admin.plans.update', $plan), $this->valid(['name' => '', 'description' => '残る説明']))
            ->assertRedirect($edit)
            ->assertSessionHasErrors('name')
            ->assertSessionHasInput('description', '残る説明');

        $this->assertSame('元の名前', $plan->fresh()->name);
    }

    public function test_editing_duration_and_quota_does_not_change_existing_users(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create(['duration_days' => 30, 'default_meeting_quota' => 4]);
        $user = User::factory()->inProgress()->withPlan($plan)->create();
        $expiresAt = $user->plan_expires_at->copy();

        $this->actingAs($admin)->put(route('admin.plans.update', $plan), $this->valid(['duration_days' => 365, 'default_meeting_quota' => 24]))
            ->assertSessionHasNoErrors();

        $this->assertSame(365, $plan->fresh()->duration_days);
        $this->assertSame(24, $plan->fresh()->default_meeting_quota);

        $user = $user->fresh();
        $this->assertSame(4, $user->max_meetings);
        $this->assertTrue($user->plan_expires_at->equalTo($expiresAt));
        $this->assertSame($plan->id, $user->plan_id);
    }

    public function test_boundary_values_are_validated_like_store(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();

        foreach ([['duration_days', 3651], ['default_meeting_quota', 1001], ['name', str_repeat('あ', 101)]] as [$field, $value]) {
            $this->actingAs($admin)->put(route('admin.plans.update', $plan), $this->valid([$field => $value]))
                ->assertSessionHasErrors($field);
        }

        $this->actingAs($admin)->put(route('admin.plans.update', $plan), $this->valid(['duration_days' => 3650, 'default_meeting_quota' => 1000]))
            ->assertSessionHasNoErrors();
    }
}
