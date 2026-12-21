<?php

declare(strict_types=1);

namespace App\Services\Contracts;

use App\Exceptions\Payment\StripeCheckoutException;
use App\Models\Payment;
use App\Services\Stripe\CheckoutSession;

/**
 * Stripe の決済画面(Checkout Session)を作るクライアント。テストでは差し替えて Stripe に接続しない。
 */
interface StripeCheckoutClientContract
{
    /**
     * @throws StripeCheckoutException Stripe との通信の失敗・キーの未設定など
     */
    public function createSession(Payment $payment, string $successUrl, string $cancelUrl): CheckoutSession;
}
