<?php

declare(strict_types=1);

namespace App\UseCases\StripeWebhook;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\UseCases\MeetingQuota\PurchaseQuotaAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Checkout\Session;
use Stripe\Event;

/**
 * 署名を確認済みの Stripe の通知を、購入記録と残面談回数に反映するユースケース。
 *
 * 購入記録を行ロックしてから状態を見るため、同じ通知が重複・同時に届いても加算は 1 回だけになる。
 * 対象外の種類の通知は何もしない。カードが拒否されても受講生は同じ決済画面でやり直せるので、
 * `payment_intent.payment_failed` では失敗にしない。
 */
final class HandleAction
{
    public function __construct(private readonly PurchaseQuotaAction $purchase) {}

    public function __invoke(Event $event): void
    {
        match ($event->type) {
            Event::TYPE_CHECKOUT_SESSION_COMPLETED => $this->completed($event->data->object),
            Event::TYPE_CHECKOUT_SESSION_ASYNC_PAYMENT_SUCCEEDED => $this->succeed($event->data->object),
            Event::TYPE_CHECKOUT_SESSION_ASYNC_PAYMENT_FAILED,
            Event::TYPE_CHECKOUT_SESSION_EXPIRED => $this->fail($event->data->object),
            default => null,
        };
    }

    /**
     * コンビニ払いなど後から入金される方法では、この時点は未入金(unpaid)。入金の通知を待つ。
     */
    private function completed(Session $session): void
    {
        if ($session->payment_status === Session::PAYMENT_STATUS_UNPAID) {
            return;
        }

        $this->succeed($session);
    }

    private function succeed(Session $session): void
    {
        DB::transaction(function () use ($session) {
            $payment = $this->lockPayment($session);

            if ($payment === null || in_array($payment->status, [PaymentStatus::Succeeded, PaymentStatus::Refunded], true)) {
                return;
            }

            $payment->update([
                'status' => PaymentStatus::Succeeded,
                'stripe_payment_intent_id' => $session->payment_intent,
                'paid_at' => now(),
            ]);

            ($this->purchase)($payment);
        });
    }

    private function fail(Session $session): void
    {
        DB::transaction(function () use ($session) {
            $payment = $this->lockPayment($session);

            if ($payment?->status === PaymentStatus::Pending) {
                $payment->update(['status' => PaymentStatus::Failed]);
            }
        });
    }

    private function lockPayment(Session $session): ?Payment
    {
        $payment = Payment::query()
            ->where('stripe_checkout_session_id', $session->id)
            ->lockForUpdate()
            ->first();

        if ($payment === null) {
            Log::warning('stripe.payment_not_found', ['checkout_session_id' => $session->id]);
        }

        return $payment;
    }
}
