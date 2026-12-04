<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MeetingPack;

/**
 * 面談パックに購入履歴があるかを判定する(削除ガード用)。
 *
 * 購入履歴の Payment モデルは「追加面談購入」Feature の所有で、現状は未実装。
 * 詳細画面の Blade も同じ前提(`class_exists(Payment)` で出し分け)なので、ここも同じ作りにして、
 * Payment が導入されて `MeetingPack::payments()` が定義された時点で自動的に判定が効くようにしている。
 * Payment 導入時は、この判定が実データで効くことを確認すること。
 */
class MeetingPackPurchaseChecker
{
    public function hasPurchases(MeetingPack $pack): bool
    {
        if (! class_exists('App\\Models\\Payment') || ! method_exists($pack, 'payments')) {
            return false;
        }

        return $pack->payments()->exists();
    }
}
