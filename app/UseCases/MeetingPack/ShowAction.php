<?php

declare(strict_types=1);

namespace App\UseCases\MeetingPack;

use App\Models\MeetingPack;

/**
 * 面談パック詳細に必要な関連(作成者・最終更新者・直近 20 件の購入履歴)を読み込むユースケース。
 */
final class ShowAction
{
    public function __invoke(MeetingPack $pack): MeetingPack
    {
        return $pack->load([
            'createdBy',
            'updatedBy',
            'payments' => fn ($query) => $query->with('user')->orderByDesc('created_at')->limit(20),
        ]);
    }
}
