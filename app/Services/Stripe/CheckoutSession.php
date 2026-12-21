<?php

declare(strict_types=1);

namespace App\Services\Stripe;

/**
 * 作成した決済画面の ID と URL。
 */
final class CheckoutSession
{
    public function __construct(
        public readonly string $id,
        public readonly string $url,
    ) {}
}
