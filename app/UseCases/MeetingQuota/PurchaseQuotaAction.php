<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuota;

use App\Enums\MeetingQuotaTransactionType;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;

/**
 * 決済が完了した追加面談の回数を加算するユースケース。
 *
 * 回数は購入時点の控え(`Payment.quantity`)を使う。同じ購入への 2 回目の INSERT は
 * `related_payment_id` の UNIQUE 制約で失敗する。
 */
final class PurchaseQuotaAction
{
    public function __invoke(Payment $payment): MeetingQuotaTransaction
    {
        return DB::transaction(fn () => MeetingQuotaTransaction::create([
            'user_id' => $payment->user_id,
            'type' => MeetingQuotaTransactionType::Purchased,
            'amount' => $payment->quantity,
            'related_payment_id' => $payment->id,
            'occurred_at' => now(),
        ]));
    }
}
