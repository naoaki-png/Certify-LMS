<?php

declare(strict_types=1);

namespace App\UseCases\MeetingPack;

use App\Models\MeetingPack;

/**
 * 面談パック詳細に必要な関連(作成者・最終更新者)を読み込むユースケース。
 *
 * 購入履歴(直近 20 件)は Payment モデルが導入された時点で、ここで `payments` を eager load する。
 * 現状は Blade 側が「購入はまだありません」を出す作り。
 */
final class ShowAction
{
    public function __invoke(MeetingPack $pack): MeetingPack
    {
        return $pack->load(['createdBy', 'updatedBy']);
    }
}
