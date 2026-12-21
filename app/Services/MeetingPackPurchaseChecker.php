<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MeetingPack;

/**
 * 面談パックに購入履歴があるかを判定する(削除ガード用)。保留・失敗の購入記録も履歴に含める。
 */
class MeetingPackPurchaseChecker
{
    public function hasPurchases(MeetingPack $pack): bool
    {
        return $pack->payments()->exists();
    }
}
