<?php

declare(strict_types=1);

namespace App\Exceptions\MeetingPack;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 削除条件を満たさない面談パックを削除しようとした際の例外(HTTP 409)。
 * 公開中のパック、または購入履歴があるパックは(下書き・アーカイブ済みでも)削除できない。
 */
final class MeetingPackNotDeletableException extends ConflictHttpException
{
    public static function published(): self
    {
        return new self('公開中の面談パックは削除できません。先にアーカイブしてください。');
    }

    public static function hasPurchases(): self
    {
        return new self('購入履歴がある面談パックは削除できません。履歴を残すため、アーカイブしてください。');
    }

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }
}
