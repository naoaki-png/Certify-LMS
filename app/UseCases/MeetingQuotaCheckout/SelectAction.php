<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuotaCheckout;

use App\Models\MeetingPack;
use Illuminate\Database\Eloquent\Collection;

/**
 * 受講生が購入できる(公開中の)面談パックを並び順で返すユースケース。
 */
final class SelectAction
{
    /**
     * @return Collection<int, MeetingPack>
     */
    public function __invoke(): Collection
    {
        return MeetingPack::query()->published()->ordered()->get();
    }
}
