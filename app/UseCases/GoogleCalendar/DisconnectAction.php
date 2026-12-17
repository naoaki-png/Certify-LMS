<?php

declare(strict_types=1);

namespace App\UseCases\GoogleCalendar;

use App\Models\GoogleCredential;
use App\Models\User;

/**
 * コーチの Google カレンダー連携を解除するユースケース。
 *
 * 連携情報を削除するだけで、Google 側に登録済みの予定は残す(画面の説明どおり)。
 * 未連携のコーチが呼んでも何もしない。
 */
final class DisconnectAction
{
    public function __invoke(User $coach): void
    {
        GoogleCredential::query()->where('user_id', $coach->id)->delete();
    }
}
