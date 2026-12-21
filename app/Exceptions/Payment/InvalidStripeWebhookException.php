<?php

declare(strict_types=1);

namespace App\Exceptions\Payment;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Throwable;

/**
 * 署名または本文が不正な Stripe の通知(HTTP 400)。
 */
final class InvalidStripeWebhookException extends BadRequestHttpException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('通知の署名を確認できませんでした。', $previous);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], $this->getStatusCode());
    }
}
