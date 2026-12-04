<?php

declare(strict_types=1);

namespace App\UseCases\MeetingPack;

use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 面談パックを更新するユースケース。`status` は本 Action では更新せず、状態遷移用の Action に責務分離する。
 * 公開中でも面談回数・価格は編集できる(購入済みの履歴には影響せず、以降の購入に反映される)。
 */
final class UpdateAction
{
    /**
     * @param array{name: string, description?: ?string, meeting_count: int, price: int, stripe_price_id?: ?string, sort_order?: ?int} $validated
     */
    public function __invoke(MeetingPack $pack, User $admin, array $validated): MeetingPack
    {
        return DB::transaction(function () use ($pack, $admin, $validated) {
            $pack->update([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'meeting_count' => $validated['meeting_count'],
                'price' => $validated['price'],
                'stripe_price_id' => $validated['stripe_price_id'] ?? null,
                'sort_order' => $validated['sort_order'] ?? 0,
                'updated_by_user_id' => $admin->id,
            ]);

            return $pack->fresh();
        });
    }
}
