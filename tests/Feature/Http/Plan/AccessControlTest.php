<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 10 本の全ルート。[HTTP メソッド, ルート名, プランを渡すか]
     *
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function routes(): array
    {
        return [
            'index' => ['GET', 'index', false],
            'create' => ['GET', 'create', false],
            'store' => ['POST', 'store', false],
            'show' => ['GET', 'show', true],
            'edit' => ['GET', 'edit', true],
            'update' => ['PATCH', 'update', true],
            'destroy' => ['DELETE', 'destroy', true],
            'publish' => ['POST', 'publish', true],
            'archive' => ['POST', 'archive', true],
            'unarchive' => ['POST', 'unarchive', true],
        ];
    }

    /**
     * @dataProvider routes
     */
    public function test_student_and_coach_get_403_on_every_route(string $method, string $name, bool $withPlan): void
    {
        $plan = Plan::factory()->draft()->create();
        $url = route("admin.plans.{$name}", $withPlan ? [$plan] : []);

        foreach ([User::factory()->student()->create(), User::factory()->coach()->create()] as $user) {
            $this->actingAs($user)->call($method, $url, ['name' => 'x'])->assertForbidden();
        }

        $this->assertModelExists($plan);
        $this->assertSame('draft', $plan->fresh()->status->value);
    }

    /**
     * @dataProvider routes
     */
    public function test_guest_is_redirected_to_login(string $method, string $name, bool $withPlan): void
    {
        $plan = Plan::factory()->draft()->create();
        $url = route("admin.plans.{$name}", $withPlan ? [$plan] : []);

        $this->call($method, $url)->assertRedirect(route('login'));
    }

    public function test_admin_can_open_every_get_route(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->create();

        foreach ([
            route('admin.plans.index'),
            route('admin.plans.create'),
            route('admin.plans.show', $plan),
            route('admin.plans.edit', $plan),
        ] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
    }

    public function test_unknown_plan_id_returns_404(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/admin/plans/does-not-exist')->assertNotFound();
        $this->actingAs($admin)->get('/admin/plans/does-not-exist/edit')->assertNotFound();
    }
}
