<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Stripe になりすまして、通知に付ける署名(Stripe-Signature ヘッダー)を作る。
 */
trait SignsStripeWebhooks
{
    /**
     * 署名は「送った時刻 + 本文」を合言葉でハッシュ化したもの。
     *
     * @param string|null $secret 合言葉。null なら設定(phpunit.xml)の値
     * @param int|null $timestamp 送った時刻。null なら今
     */
    protected function stripeSignature(string $payload, ?string $secret = null, ?int $timestamp = null): string
    {
        $secret ??= (string) config('services.stripe.webhook_secret');
        $timestamp ??= time();

        return "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
    }
}
