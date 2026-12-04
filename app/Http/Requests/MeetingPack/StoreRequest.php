<?php

declare(strict_types=1);

namespace App\Http\Requests\MeetingPack;

use App\Models\MeetingPack;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 面談パック新規作成リクエスト。入力範囲は S-B-02 のメンター回答(2026-11-11)に従う。
 *
 * - 価格は 0 円も可 / 並び順は 0 以上で上限なし(ただし DB の列 `unsignedInteger` を超える値は 500 になるため、列の上限で止める)
 * - パック名・並び順は重複を許すので unique ルールは付けない
 */
class StoreRequest extends FormRequest
{
    /** meeting_packs.sort_order(unsignedInteger)の最大値。業務上の上限ではなく DB の型の限界。 */
    public const SORT_ORDER_DB_MAX = 4294967295;

    public function authorize(): bool
    {
        return $this->user()?->can('create', MeetingPack::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'meeting_count' => ['required', 'integer', 'min:1', 'max:100'],
            'price' => ['required', 'integer', 'min:0', 'max:1000000'],
            'stripe_price_id' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:'.self::SORT_ORDER_DB_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'SKU 名',
            'description' => '説明',
            'meeting_count' => '面談回数',
            'price' => '価格',
            'stripe_price_id' => 'Stripe Price ID',
            'sort_order' => '並び順',
        ];
    }
}
