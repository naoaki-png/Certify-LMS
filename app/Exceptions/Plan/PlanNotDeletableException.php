<?php

declare(strict_types=1);

namespace App\Exceptions\Plan;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 削除条件を満たさないプランを削除しようとした際の例外(HTTP 409)。
 * 削除できるのは「下書き かつ 受講者が 0 人」のプランだけ。プラン履歴(user_plan_logs)が残っているプランも、
 * DB の参照制約(restrictOnDelete)で 500 になる前に、理由の分かるエラーにする。
 */
final class PlanNotDeletableException extends ConflictHttpException
{
    public static function published(): self
    {
        return new self('公開中のプランは削除できません。先にアーカイブしてください。');
    }

    public static function archived(): self
    {
        return new self('アーカイブ済みのプランは削除できません。削除するには、先に下書きへ戻してください。');
    }

    public static function hasUsers(): self
    {
        return new self('受講者が紐づいているプランは削除できません。');
    }

    public static function hasPlanLogs(): self
    {
        return new self('プラン履歴が残っているプランは削除できません。履歴を残すため、アーカイブしてください。');
    }

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }
}
