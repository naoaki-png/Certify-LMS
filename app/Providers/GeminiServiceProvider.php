<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Contracts\GeminiClientContract;
use App\Services\Gemini\GeminiClient;
use Illuminate\Support\ServiceProvider;

/**
 * Gemini 連携(S-A-02)の依存登録。
 */
final class GeminiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(
            GeminiClientContract::class,
            fn () => new GeminiClient(
                config('ai-chat.gemini.api_key'),
                config('ai-chat.gemini.model'),
                config('ai-chat.gemini.timeout'),
            ),
        );
    }
}
