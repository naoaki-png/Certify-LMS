<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuotaCheckout;

use App\Enums\MeetingPackStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\Payment\CheckoutUnavailableException;
use App\Exceptions\Payment\MeetingPackNotPurchasableException;
use App\Exceptions\Payment\StripeCheckoutException;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\Services\Contracts\StripeCheckoutClientContract;
use Illuminate\Support\Facades\Log;

/**
 * 追加面談の購入を始めるユースケース。「保留」の購入記録を作ってから Stripe の決済画面を作り、その URL を返す。
 *
 * Stripe との通信を待つ間 DB をロックしないよう、全体をトランザクションで囲まない。
 */
final class CreateAction
{
    public function __construct(private readonly StripeCheckoutClientContract $stripe) {}

    /**
     * @throws MeetingPackNotPurchasableException 公開中でない面談パック
     * @throws CheckoutUnavailableException 決済画面を作れなかった(購入記録は「失敗」にする)
     */
    public function __invoke(User $student, MeetingPack $pack): string
    {
        if ($pack->status !== MeetingPackStatus::Published) {
            throw new MeetingPackNotPurchasableException;
        }

        $payment = Payment::create([
            'user_id' => $student->id,
            'meeting_pack_id' => $pack->id,
            'amount' => $pack->price,
            'quantity' => $pack->meeting_count,
            'status' => PaymentStatus::Pending,
        ]);

        try {
            $session = $this->stripe->createSession(
                $payment,
                // {CHECKOUT_SESSION_ID} は Stripe が実際の ID に置き換える
                route('meeting-quota.success').'?session_id={CHECKOUT_SESSION_ID}',
                route('meeting-quota.checkout.select'),
            );
        } catch (StripeCheckoutException $e) {
            $payment->update(['status' => PaymentStatus::Failed]);
            Log::error('stripe.checkout_failed', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);

            throw new CheckoutUnavailableException($e);
        }

        $payment->update(['stripe_checkout_session_id' => $session->id]);

        return $session->url;
    }
}
