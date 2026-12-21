<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuotaCheckout;

use App\Models\Payment;
use App\Models\User;

/**
 * 完了画面に出す本人の購入記録を返すユースケース。他人の購入や不明な ID では null を返す。
 */
final class SuccessAction
{
    public function __invoke(User $student, ?string $sessionId): ?Payment
    {
        if ($sessionId === null) {
            return null;
        }

        return Payment::query()
            ->where('user_id', $student->id)
            ->where('stripe_checkout_session_id', $sessionId)
            ->with('meetingPack')
            ->first();
    }
}
