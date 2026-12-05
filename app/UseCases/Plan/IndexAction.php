<?php

declare(strict_types=1);

namespace App\UseCases\Plan;

use App\Enums\PlanStatus;
use App\Models\Plan;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * admin 用のプラン一覧をフィルタ付きで取得するユースケース。
 * 並び順は「公開中 → 並び順の昇順 → 作成日時の新しい順」(メンター推奨: 公開中を優先)。1 ページ 20 件。
 * 各行の受講者数は、受講状態を問わず plan に紐づくユーザー全員(withCount で集計し、件数に比例してクエリを増やさない)。
 */
final class IndexAction
{
    public function __invoke(
        ?string $keyword,
        ?PlanStatus $status,
        int $perPage = 20,
    ): LengthAwarePaginator {
        $query = Plan::query()->withCount('users');

        if ($keyword !== null && $keyword !== '') {
            $query->where('name', 'LIKE', '%'.$keyword.'%');
        }

        if ($status !== null) {
            $query->where('status', $status->value);
        }

        return $query
            ->orderByRaw("CASE WHEN status = 'published' THEN 0 ELSE 1 END")
            ->ordered()
            ->paginate($perPage)
            ->withQueryString();
    }
}
