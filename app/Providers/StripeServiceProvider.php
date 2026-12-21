<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Contracts\StripeCheckoutClientContract;
use App\Services\Stripe\StripeCheckoutClient;
use App\Services\Stripe\StripeWebhookVerifier;
use Illuminate\Support\ServiceProvider;

/**
 * Stripe 連携(S-A-03)の依存登録。
 */
final class StripeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(
            StripeCheckoutClientContract::class,
            fn () => new StripeCheckoutClient(config('services.stripe.secret')),
        );

        $this->app->bind(
            StripeWebhookVerifier::class,
            fn () => new StripeWebhookVerifier(config('services.stripe.webhook_secret')),
        );
    }
}
