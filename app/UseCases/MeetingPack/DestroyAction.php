<?php

declare(strict_types=1);

namespace App\UseCases\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Exceptions\MeetingPack\MeetingPackNotDeletableException;
use App\Models\MeetingPack;
use App\Services\MeetingPackPurchaseChecker;
use Illuminate\Support\Facades\DB;

/**
 * 面談パックを物理削除するユースケース。
 * 公開中は削除不可。購入履歴があるパックは、下書き・アーカイブ済みでも削除不可(履歴を孤立させないため)。
 */
final class DestroyAction
{
    public function __construct(private readonly MeetingPackPurchaseChecker $purchaseChecker) {}

    /**
     * @throws MeetingPackNotDeletableException 公開中、または購入履歴があるパック
     */
    public function __invoke(MeetingPack $pack): void
    {
        if ($pack->status === MeetingPackStatus::Published) {
            throw MeetingPackNotDeletableException::published();
        }

        if ($this->purchaseChecker->hasPurchases($pack)) {
            throw MeetingPackNotDeletableException::hasPurchases();
        }

        DB::transaction(fn () => $pack->delete());
    }
}
