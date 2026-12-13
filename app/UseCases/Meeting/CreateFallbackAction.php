<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\EnrollmentStatus;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * 予約画面のエントリポイント(URL に Enrollment 無し)で、選択肢として並べる受講登録を返す Action。
 *
 * 対象は学習中 / 合格の受講登録。未ログイン(ユーザー無し)のときは空のコレクションを返す。
 */
final class CreateFallbackAction
{
    /**
     * @return Collection<int, Enrollment>
     */
    public function __invoke(?User $user): Collection
    {
        $enrollments = $user
            ?->enrollments()
            ->whereIn('status', [EnrollmentStatus::Learning->value, EnrollmentStatus::Passed->value])
            ->with('certification')
            ->get();

        return $enrollments ?? collect();
    }
}
