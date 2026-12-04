<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 10 本の全ルート。[HTTP メソッド, ルート名, パックを渡すか]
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
    public function test_student_and_coach_get_403_on_every_route(string $method, string $name, bool $withPack): void
    {
        $pack = MeetingPack::factory()->draft()->create();
        $url = route("admin.meeting-packs.{$name}", $withPack ? [$pack] : []);

        foreach ([User::factory()->student()->create(), User::factory()->coach()->create()] as $user) {
            $this->actingAs($user)->call($method, $url, ['name' => 'x'])->assertForbidden();
        }

        $this->assertModelExists($pack);
        $this->assertSame('draft', $pack->fresh()->status->value);
    }

    /**
     * @dataProvider routes
     */
    public function test_guest_is_redirected_to_login(string $method, string $name, bool $withPack): void
    {
        $pack = MeetingPack::factory()->draft()->create();
        $url = route("admin.meeting-packs.{$name}", $withPack ? [$pack] : []);

        $this->call($method, $url)->assertRedirect(route('login'));
    }

    public function test_admin_can_open_every_get_route(): void
    {
        $admin = User::factory()->admin()->create();
        $pack = MeetingPack::factory()->create();

        foreach ([
            route('admin.meeting-packs.index'),
            route('admin.meeting-packs.create'),
            route('admin.meeting-packs.show', $pack),
            route('admin.meeting-packs.edit', $pack),
        ] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
    }
}
