<?php

declare(strict_types=1);

namespace App\Services\Stripe;

use App\Exceptions\Payment\StripeCheckoutException;
use App\Models\Payment;
use App\Services\Contracts\StripeCheckoutClientContract;
use Stripe\Exception\ExceptionInterface;
use Stripe\StripeClient;

/**
 * 本物の Stripe に接続して決済画面を作るクライアント。
 */
final class StripeCheckoutClient implements StripeCheckoutClientContract
{
    public function __construct(private readonly ?string $secret) {}

    public function createSession(Payment $payment, string $successUrl, string $cancelUrl): CheckoutSession
    {
        if (blank($this->secret)) {
            throw new StripeCheckoutException('STRIPE_SECRET が設定されていません。');
        }

        try {
            $session = (new StripeClient($this->secret))->checkout->sessions->create([
                'mode' => 'payment',
                'locale' => 'ja',
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'jpy',
                        // 円は小数の無い通貨なので、価格をそのまま渡す(100 倍しない)
                        'unit_amount' => $payment->amount,
                        'product_data' => ['name' => $payment->meetingPack->name],
                    ],
                ]],
                'client_reference_id' => $payment->id,
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
            ]);
        } catch (ExceptionInterface $e) {
            throw new StripeCheckoutException($e->getMessage(), previous: $e);
        }

        return new CheckoutSession($session->id, (string) $session->url);
    }
}
