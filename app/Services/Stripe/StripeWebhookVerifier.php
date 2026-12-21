<?php

declare(strict_types=1);

namespace App\Services\Stripe;

use App\Exceptions\Payment\InvalidStripeWebhookException;
use RuntimeException;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

/**
 * Stripe からの通知の署名を確かめ、本物なら Event に変換する。
 */
final class StripeWebhookVerifier
{
    public function __construct(private readonly ?string $secret) {}

    /**
     * @param string $payload 受け取った本文そのまま(整形すると署名が合わなくなる)
     *
     * @throws InvalidStripeWebhookException 署名または本文が不正
     */
    public function verify(string $payload, string $signature): Event
    {
        // 空の合言葉で検証すると誰でも署名を作れてしまうため、未設定なら必ず止める
        if (blank($this->secret)) {
            throw new RuntimeException('STRIPE_WEBHOOK_SECRET が設定されていません。');
        }

        try {
            return Webhook::constructEvent($payload, $signature, $this->secret);
        } catch (SignatureVerificationException|UnexpectedValueException $e) {
            throw new InvalidStripeWebhookException($e);
        }
    }
}
