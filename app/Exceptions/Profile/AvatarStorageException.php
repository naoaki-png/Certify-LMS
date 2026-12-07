<?php

declare(strict_types=1);

namespace App\Exceptions\Profile;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * アイコン画像のストレージ保存に失敗した場合に throw される。
 */
final class AvatarStorageException extends HttpException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct(500, '画像の保存に失敗しました。時間をおいて再度お試しください。', $previous);
    }
}
