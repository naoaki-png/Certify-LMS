<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_list(): void
    {
        $admin = User::factory()->admin()->create();
        Plan::factory()->published()->create(['name' => '3 ヶ月プラン']);

        $response = $this->actingAs($admin)->get(route('admin.plans.index'));

        $response->assertOk();
        $response->assertViewIs('plan.management.index');
        $response->assertSee('3 ヶ月プラン');
    }

    public function test_published_first_then_sort_order_asc_then_created_at_desc(): void
    {
        $admin = User::factory()->admin()->create();
        Plan::factory()->draft()->create(['name' => 'draft-0', 'sort_order' => 0]);
        Plan::factory()->published()->create(['name' => 'pub-20', 'sort_order' => 20]);
        Plan::factory()->published()->create(['name' => 'pub-10-old', 'sort_order' => 10, 'created_at' => now()->subDay()]);
        Plan::factory()->published()->create(['name' => 'pub-10-new', 'sort_order' => 10, 'created_at' => now()]);
        Plan::factory()->archived()->create(['name' => 'arch-5', 'sort_order' => 5]);

        $names = $this->actingAs($admin)
            ->get(route('admin.plans.index'))
            ->viewData('plans')
            ->pluck('name')
            ->all();

        $this->assertSame(['pub-10-new', 'pub-10-old', 'pub-20', 'draft-0', 'arch-5'], $names);
    }

    public function test_paginates_by_20_per_page(): void
    {
        $admin = User::factory()->admin()->create();
        Plan::factory()->count(21)->create();

        $page1 = $this->actingAs($admin)->get(route('admin.plans.index'))->viewData('plans');
        $page2 = $this->actingAs($admin)->get(route('admin.plans.index', ['page' => 2]))->viewData('plans');

        $this->assertCount(20, $page1);
        $this->assertCount(1, $page2);
        $this->assertSame(21, $page1->total());
    }

    public function test_keyword_filters_by_partial_name(): void
    {
        $admin = User::factory()->admin()->create();
        Plan::factory()->create(['name' => 'おためし 1 ヶ月']);
        Plan::factory()->create(['name' => '本試験直前 3 ヶ月']);

        $response = $this->actingAs($admin)->get(route('admin.plans.index', ['keyword' => '直前']));

        $response->assertSee('本試験直前 3 ヶ月');
        $response->assertDontSee('おためし 1 ヶ月');
    }

    public function test_status_filter_narrows_to_selected_status(): void
    {
        $admin = User::factory()->admin()->create();
        Plan::factory()->draft()->create(['name' => 'D-plan']);
        Plan::factory()->published()->create(['name' => 'P-plan']);
        Plan::factory()->archived()->create(['name' => 'A-plan']);

        foreach (['draft' => 'D-plan', 'published' => 'P-plan', 'archived' => 'A-plan'] as $status => $name) {
            $names = $this->actingAs($admin)
                ->get(route('admin.plans.index', ['status' => $status]))
                ->viewData('plans')
                ->pluck('name')
                ->all();

            $this->assertSame([$name], $names);
        }

        $all = $this->actingAs($admin)->get(route('admin.plans.index'))->viewData('plans');
        $this->assertSame(3, $all->total());
    }

    public function test_filters_are_kept_on_page_links(): void
    {
        $admin = User::factory()->admin()->create();
        Plan::factory()->published()->count(21)->create();
        Plan::factory()->draft()->create();

        $response = $this->actingAs($admin)->get(route('admin.plans.index', ['status' => 'published', 'keyword' => '']));

        $this->assertSame(21, $response->viewData('plans')->total());
        $this->assertStringContainsString('status=published', (string) $response->viewData('plans')->nextPageUrl());
    }

    public function test_invalid_status_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.plans.index', ['status' => 'unknown']))
            ->assertSessionHasErrors('status');
    }

    public function test_user_count_includes_every_user_status(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create();
        User::factory()->inProgress()->create(['plan_id' => $plan->id]);
        User::factory()->graduated()->create(['plan_id' => $plan->id]);
        User::factory()->withdrawn()->create(['plan_id' => $plan->id]);
        User::factory()->invited()->create(['plan_id' => $plan->id]);
        $other = Plan::factory()->published()->create();

        $plans = $this->actingAs($admin)->get(route('admin.plans.index'))->viewData('plans')->keyBy('id');

        $this->assertSame(4, $plans[$plan->id]->users_count);
        $this->assertSame(0, $plans[$other->id]->users_count);
    }

    public function test_query_count_does_not_grow_with_number_of_plans(): void
    {
        $admin = User::factory()->admin()->create();

        Plan::factory()->count(3)->create()->each(
            fn (Plan $plan) => User::factory()->inProgress()->count(2)->create(['plan_id' => $plan->id]),
        );
        $few = $this->countQueries($admin);

        Plan::factory()->count(15)->create()->each(
            fn (Plan $plan) => User::factory()->inProgress()->count(2)->create(['plan_id' => $plan->id]),
        );
        $many = $this->countQueries($admin);

        $this->assertSame($few, $many, "プラン 3 件: {$few} 本 / 18 件: {$many} 本(件数に依らず一定であること)");
    }

    private function countQueries(User $admin): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get(route('admin.plans.index'))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
