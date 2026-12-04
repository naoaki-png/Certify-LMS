<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StoreTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function validInput(array $overrides = []): array
    {
        return array_merge([
            'name' => '5 回パック',
            'description' => '説明',
            'meeting_count' => 5,
            'price' => 12000,
            'stripe_price_id' => '',
            'sort_order' => 20,
        ], $overrides);
    }

    private function submit(User $admin, array $input): TestResponse
    {
        return $this->actingAs($admin)
            ->from(route('admin.meeting-packs.create'))
            ->post(route('admin.meeting-packs.store'), $input);
    }

    public function test_create_form_is_shown_to_admin(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.meeting-packs.create'))
            ->assertOk()
            ->assertViewIs('meeting-pack.management.create');
    }

    public function test_admin_creates_draft_and_records_creator(): void
    {
        $admin = User::factory()->admin()->create();

        $response = $this->submit($admin, $this->validInput());

        $pack = MeetingPack::query()->firstOrFail();
        $response->assertRedirect(route('admin.meeting-packs.show', $pack));
        $response->assertSessionHas('success');
        $this->assertSame(MeetingPackStatus::Draft, $pack->status);
        $this->assertSame('5 回パック', $pack->name);
        $this->assertSame(5, $pack->meeting_count);
        $this->assertSame(12000, $pack->price);
        $this->assertNull($pack->stripe_price_id);
        $this->assertSame($admin->id, $pack->created_by_user_id);
        $this->assertSame($admin->id, $pack->updated_by_user_id);
    }

    public function test_status_in_input_is_ignored_and_always_draft(): void
    {
        $admin = User::factory()->admin()->create();

        $this->submit($admin, $this->validInput(['status' => 'published']));

        $this->assertSame(MeetingPackStatus::Draft, MeetingPack::query()->firstOrFail()->status);
    }

    public function test_optional_fields_can_be_omitted(): void
    {
        $admin = User::factory()->admin()->create();

        $this->submit($admin, [
            'name' => '最小',
            'meeting_count' => 1,
            'price' => 0,
        ])->assertSessionHasNoErrors();

        $pack = MeetingPack::query()->firstOrFail();
        $this->assertNull($pack->description);
        $this->assertSame(0, $pack->sort_order);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function requiredFields(): array
    {
        return [
            'name' => ['name'],
            'meeting_count' => ['meeting_count'],
            'price' => ['price'],
        ];
    }

    /**
     * @dataProvider requiredFields
     */
    public function test_required_fields_are_validated_and_input_is_kept(string $field): void
    {
        $admin = User::factory()->admin()->create();
        $input = $this->validInput(['description' => '残る説明']);
        unset($input[$field]);

        $response = $this->submit($admin, $input);

        $response->assertRedirect(route('admin.meeting-packs.create'));
        $response->assertSessionHasErrors($field);
        $response->assertSessionHasInput('description', '残る説明');
        $this->assertSame(0, MeetingPack::query()->count());
    }

    /**
     * 境界値: [項目, 通る値, 通らない値]。上限ちょうどと 1 つ超えた値の両方を見る。
     *
     * @return array<string, array{0: string, 1: mixed, 2: mixed}>
     */
    public static function boundaries(): array
    {
        return [
            'name 100/101' => ['name', str_repeat('あ', 100), str_repeat('あ', 101)],
            'description 2000/2001' => ['description', str_repeat('a', 2000), str_repeat('a', 2001)],
            'stripe_price_id 255/256' => ['stripe_price_id', str_repeat('p', 255), str_repeat('p', 256)],
        ];
    }

    /**
     * @dataProvider boundaries
     */
    public function test_string_length_boundaries(string $field, string $ok, string $ng): void
    {
        $admin = User::factory()->admin()->create();

        $this->submit($admin, $this->validInput([$field => $ok]))->assertSessionHasNoErrors();
        $this->submit($admin, $this->validInput([$field => $ng]))->assertSessionHasErrors($field);
    }

    public function test_meeting_count_boundaries(): void
    {
        $admin = User::factory()->admin()->create();

        foreach ([1, 100] as $ok) {
            $this->submit($admin, $this->validInput(['meeting_count' => $ok]))->assertSessionHasNoErrors();
        }
        foreach ([0, 101, -1, 'abc', 1.5] as $ng) {
            $this->submit($admin, $this->validInput(['meeting_count' => $ng]))->assertSessionHasErrors('meeting_count');
        }
    }

    public function test_price_boundaries_allow_zero_yen(): void
    {
        $admin = User::factory()->admin()->create();

        foreach ([0, 1000000] as $ok) {
            $this->submit($admin, $this->validInput(['price' => $ok]))->assertSessionHasNoErrors();
        }
        foreach ([-1, 1000001, 'abc'] as $ng) {
            $this->submit($admin, $this->validInput(['price' => $ng]))->assertSessionHasErrors('price');
        }
        $this->assertDatabaseHas('meeting_packs', ['price' => 0]);
    }

    public function test_sort_order_has_no_business_upper_limit_but_stops_at_db_column_limit(): void
    {
        $admin = User::factory()->admin()->create();

        foreach ([null, 0, 9999, 10000, 4294967295] as $ok) {
            $this->submit($admin, $this->validInput(['sort_order' => $ok]))->assertSessionHasNoErrors();
        }
        foreach ([-1, 1.5, 'abc', 4294967296] as $ng) {
            $this->submit($admin, $this->validInput(['sort_order' => $ng]))->assertSessionHasErrors('sort_order');
        }
        $this->assertDatabaseHas('meeting_packs', ['sort_order' => 4294967295]);
    }

    public function test_duplicate_name_and_sort_order_are_allowed(): void
    {
        $admin = User::factory()->admin()->create();

        $this->submit($admin, $this->validInput())->assertSessionHasNoErrors();
        $this->submit($admin, $this->validInput())->assertSessionHasNoErrors();

        $this->assertSame(2, MeetingPack::query()->where('name', '5 回パック')->where('sort_order', 20)->count());
    }
}
