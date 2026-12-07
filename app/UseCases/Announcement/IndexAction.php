<?php

declare(strict_types=1);

namespace App\UseCases\Announcement;

use App\Models\Announcement;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class IndexAction
{
    private const PER_PAGE = 20;

    /**
     * 配信履歴を新しい順に返す。
     */
    public function __invoke(): LengthAwarePaginator
    {
        return Announcement::query()
            ->with(['targetCertification', 'targetUser', 'createdBy'])
            ->orderByDesc('dispatched_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);
    }
}
