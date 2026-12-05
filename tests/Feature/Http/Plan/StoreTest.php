<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Enums\PlanStatus;
use App\Http\Requests\Plan\StoreRequest;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreTest extends TestCase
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
            'name' => '新規プラン',
            'description' => '説明',
            'duration_days' => 30,
            'default_meeting_quota' => 4,
            'sort_order' => 0,
        ], $overrides);
    }

    public function test_creates_plan_as_draft_and_records_creator(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.plans.store'), $this->valid(['name' => '作成テスト']))
            ->assertRedirect()
            ->assertSessionHas('success');

        $plan = Plan::query()->where('name', '作成テスト')->firstOrFail();
        $this->assertSame(PlanStatus::Draft, $plan->status);
        $this->assertSame($admin->id, $plan->created_by_user_id);
        $this->assertSame($admin->id, $plan->updated_by_user_id);
        $this->assertSame(30, $plan->duration_days);
        $this->assertSame(4, $plan->default_meeting_quota);
    }

    public function test_optional_fields_can_be_omitted(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.plans.store'), [
            'name' => '必須のみ',
            'duration_days' => 1,
            'default_meeting_quota' => 0,
        ])->assertSessionHasNoErrors();

        $plan = Plan::query()->where('name', '必須のみ')->firstOrFail();
        $this->assertNull($plan->description);
        $this->assertSame(0, $plan->sort_order);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function requiredFields(): array
    {
        return [
            'name' => ['name'],
            'duration_days' => ['duration_days'],
            'default_meeting_quota' => ['default_meeting_quota'],
        ];
    }

    /**
     * @dataProvider requiredFields
     */
    public function test_required_fields_return_to_form_with_errors_and_input(string $field): void
    {
        $admin = User::factory()->admin()->create();
        $create = route('admin.plans.create');
        $data = $this->valid(['name' => '入力値が残る']);
        unset($data[$field]);
        $data['description'] = '入力値が残る説明';

        $this->actingAs($admin)->from($create)->post(route('admin.plans.store'), $data)
            ->assertRedirect($create)
            ->assertSessionHasErrors($field)
            ->assertSessionHasInput('description', '入力値が残る説明');

        $this->assertSame(0, Plan::query()->count());
    }

    /**
     * 境界値。[項目, 値, 登録できるか]
     *
     * @return array<string, array{0: string, 1: mixed, 2: bool}>
     */
    public static function boundaries(): array
    {
        return [
            'name 100 文字' => ['name', str_repeat('あ', 100), true],
            'name 101 文字' => ['name', str_repeat('あ', 101), false],
            'description 2000 文字' => ['description', str_repeat('あ', 2000), true],
            'description 2001 文字' => ['description', str_repeat('あ', 2001), false],
            'duration_days 0' => ['duration_days', 0, false],
            'duration_days 1' => ['duration_days', 1, true],
            'duration_days 3650' => ['duration_days', 3650, true],
            'duration_days 3651' => ['duration_days', 3651, false],
            'duration_days 小数' => ['duration_days', 1.5, false],
            'default_meeting_quota -1' => ['default_meeting_quota', -1, false],
            'default_meeting_quota 0' => ['default_meeting_quota', 0, true],
            'default_meeting_quota 1000' => ['default_meeting_quota', 1000, true],
            'default_meeting_quota 1001' => ['default_meeting_quota', 1001, false],
            'sort_order -1' => ['sort_order', -1, false],
            'sort_order 0' => ['sort_order', 0, true],
            'sort_order 10000(上限なし)' => ['sort_order', 10000, true],
            'sort_order 小数' => ['sort_order', 1.5, false],
            'sort_order DB の最大値' => ['sort_order', StoreRequest::SORT_ORDER_DB_MAX, true],
            'sort_order DB の最大値 + 1(500 にせず入力エラー)' => ['sort_order', StoreRequest::SORT_ORDER_DB_MAX + 1, false],
        ];
    }

    /**
     * @dataProvider boundaries
     */
    public function test_boundary_values(string $field, mixed $value, bool $accepted): void
    {
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)->post(route('admin.plans.store'), $this->valid([$field => $value]));

        if ($accepted) {
            $response->assertSessionHasNoErrors();
            $this->assertSame(1, Plan::query()->count());
        } else {
            $response->assertSessionHasErrors($field);
            $this->assertSame(0, Plan::query()->count());
        }
    }

    public function test_same_name_and_sort_order_can_be_registered_twice(): void
    {
        $admin = User::factory()->admin()->create();

        foreach ([1, 2] as $_) {
            $this->actingAs($admin)->post(route('admin.plans.store'), $this->valid(['name' => '同じ名前', 'sort_order' => 5]))
                ->assertSessionHasNoErrors();
        }

        $this->assertSame(2, Plan::query()->where('name', '同じ名前')->where('sort_order', 5)->count());
    }
}
