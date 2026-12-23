<?php

declare(strict_types=1);

namespace App\Exceptions\AiChat;

/**
 * API キーが設定されていないため、Gemini を呼び出せない。
 */
final class GeminiNotConfiguredException extends GeminiException
{
    public function __construct()
    {
        parent::__construct('GEMINI_API_KEY が設定されていません。');
    }

    public function userMessage(): string
    {
        return 'AI 相談は現在利用できません。';
    }
}
