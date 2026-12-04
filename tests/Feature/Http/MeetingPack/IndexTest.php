<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Models\MeetingPack;
use App\Models\User;
use Database\Seeders\MeetingPackSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_list(): void
    {
        $admin = User::factory()->admin()->create();
        MeetingPack::factory()->published()->create(['name' => '5 回パック']);

        $response = $this->actingAs($admin)->get(route('admin.meeting-packs.index'));

        $response->assertOk();
        $response->assertViewIs('meeting-pack.management.index');
        $response->assertSee('5 回パック');
    }

    public function test_published_first_then_sort_order_asc_then_created_at_desc(): void
    {
        $admin = User::factory()->admin()->create();
        MeetingPack::factory()->draft()->create(['name' => 'draft-0', 'sort_order' => 0]);
        MeetingPack::factory()->published()->create(['name' => 'pub-20', 'sort_order' => 20]);
        MeetingPack::factory()->published()->create(['name' => 'pub-10-old', 'sort_order' => 10, 'created_at' => now()->subDay()]);
        MeetingPack::factory()->published()->create(['name' => 'pub-10-new', 'sort_order' => 10, 'created_at' => now()]);
        MeetingPack::factory()->archived()->create(['name' => 'arch-5', 'sort_order' => 5]);

        $names = $this->actingAs($admin)
            ->get(route('admin.meeting-packs.index'))
            ->viewData('plans')
            ->pluck('name')
            ->all();

        $this->assertSame(['pub-10-new', 'pub-10-old', 'pub-20', 'draft-0', 'arch-5'], $names);
    }

    public function test_paginates_by_20_per_page(): void
    {
        $admin = User::factory()->admin()->create();
        MeetingPack::factory()->count(21)->create();

        $page1 = $this->actingAs($admin)->get(route('admin.meeting-packs.index'))->viewData('plans');
        $page2 = $this->actingAs($admin)->get(route('admin.meeting-packs.index', ['page' => 2]))->viewData('plans');

        $this->assertCount(20, $page1);
        $this->assertCount(1, $page2);
        $this->assertSame(21, $page1->total());
    }

    public function test_keyword_filters_by_partial_name(): void
    {
        $admin = User::factory()->admin()->create();
        MeetingPack::factory()->create(['name' => 'おためし 1 回']);
        MeetingPack::factory()->create(['name' => '本試験直前 5 回']);

        $response = $this->actingAs($admin)->get(route('admin.meeting-packs.index', ['keyword' => '直前']));

        $response->assertSee('本試験直前 5 回');
        $response->assertDontSee('おためし 1 回');
    }

    public function test_status_filter_narrows_to_selected_status(): void
    {
        $admin = User::factory()->admin()->create();
        MeetingPack::factory()->draft()->create(['name' => 'D-pack']);
        MeetingPack::factory()->published()->create(['name' => 'P-pack']);
        MeetingPack::factory()->archived()->create(['name' => 'A-pack']);

        foreach (['draft' => 'D-pack', 'published' => 'P-pack', 'archived' => 'A-pack'] as $status => $name) {
            $names = $this->actingAs($admin)
                ->get(route('admin.meeting-packs.index', ['status' => $status]))
                ->viewData('plans')
                ->pluck('name')
                ->all();

            $this->assertSame([$name], $names, "status={$status}");
        }

        $all = $this->actingAs($admin)->get(route('admin.meeting-packs.index'))->viewData('plans');
        $this->assertCount(3, $all);
    }

    public function test_invalid_status_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.index', ['status' => 'unknown']))
            ->assertSessionHasErrors('status');
    }

    public function test_page_links_keep_filter_conditions(): void
    {
        $admin = User::factory()->admin()->create();
        MeetingPack::factory()->draft()->count(21)->create();

        $response = $this->actingAs($admin)->get(route('admin.meeting-packs.index', ['status' => 'draft']));

        $response->assertSee('status=draft&amp;page=2', false);
    }

    public function test_shows_empty_state_when_no_match(): void
    {
        $admin = User::factory()->admin()->create();
        MeetingPack::factory()->create(['name' => 'abc']);

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.index', ['keyword' => 'zzz']))
            ->assertOk()
            ->assertSee('該当する面談パックがありません');
    }

    public function test_query_count_does_not_grow_with_row_count(): void
    {
        $admin = User::factory()->admin()->create();
        MeetingPack::factory()->count(2)->create();

        $countQueries = function () use ($admin): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->actingAs($admin)->get(route('admin.meeting-packs.index'))->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $few = $countQueries();
        MeetingPack::factory()->count(15)->create();
        $many = $countQueries();

        $this->assertSame($few, $many);
    }

    public function test_seeded_data_has_every_status(): void
    {
        $admin = User::factory()->admin()->create();
        $this->seed(MeetingPackSeeder::class);

        foreach (['draft', 'published', 'archived'] as $status) {
            $plans = $this->actingAs($admin)
                ->get(route('admin.meeting-packs.index', ['status' => $status]))
                ->viewData('plans');

            $this->assertGreaterThan(0, $plans->total(), "status={$status}");
        }
    }
}
