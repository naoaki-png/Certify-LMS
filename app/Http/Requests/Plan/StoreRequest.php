<?php

declare(strict_types=1);

namespace App\Http\Requests\Plan;

use App\Models\Plan;
use Illuminate\Foundation\Http\FormRequest;

/**
 * プラン新規作成リクエスト。入力範囲は S-B-03 のメンター回答(2026-11-10)に従う。
 *
 * - 受講期間は 1〜3650 / 初期付与面談回数は 0〜1000 / 並び順は 0 以上で上限なし
 *   (ただし DB の列 `unsignedInteger` を超える値は 500 になるため、列の上限で止める)
 * - プラン名・並び順は重複を許すので unique ルールは付けない
 */
class StoreRequest extends FormRequest
{
    /** plans.sort_order(unsignedInteger)の最大値。業務上の上限ではなく DB の型の限界。 */
    public const SORT_ORDER_DB_MAX = 4294967295;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Plan::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'duration_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'default_meeting_quota' => ['required', 'integer', 'min:0', 'max:1000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:'.self::SORT_ORDER_DB_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'プラン名',
            'description' => '説明',
            'duration_days' => '受講期間',
            'default_meeting_quota' => '初期付与面談回数',
            'sort_order' => '並び順',
        ];
    }
}
