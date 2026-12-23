<?php

declare(strict_types=1);

namespace App\Services\Gemini;

/**
 * Gemini の回答と、運用の記録。
 */
final class GeminiReply
{
    public function __construct(
        public readonly string $text,
        public readonly string $model,
        public readonly ?int $inputTokens,
        public readonly ?int $outputTokens,
        public readonly int $responseTimeMs,
    ) {}
}
