<?php

declare(strict_types=1);

namespace App\UseCases\Plan;

use App\Models\Plan;

/**
 * プラン詳細に必要な関連(作成者・最終更新者・受講者)を読み込むユースケース。
 * 受講者は、受講状態を問わず plan に紐づくユーザー全員を、ページネーションなしで全件表示する。
 */
final class ShowAction
{
    public function __invoke(Plan $plan): Plan
    {
        return $plan->load(['createdBy', 'updatedBy', 'users']);
    }
}
