<?php

declare(strict_types=1);

namespace App\Exceptions\Payment;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * 公開中でない面談パックを購入しようとした際の例外(HTTP 422)。
 */
final class MeetingPackNotPurchasableException extends UnprocessableEntityHttpException
{
    public function __construct()
    {
        parent::__construct('この面談パックは現在購入できません。');
    }
}
