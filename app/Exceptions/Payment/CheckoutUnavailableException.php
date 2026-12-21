<?php

declare(strict_types=1);

namespace App\Exceptions\Payment;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * 決済画面を用意できず、購入を始められない(HTTP 503)。画面からの操作では購入画面へ戻して理由を表示する。
 */
final class CheckoutUnavailableException extends HttpException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(503, '決済画面を開けませんでした。時間をおいて、もう一度お試しください。', $previous);
    }

    public function render(Request $request): RedirectResponse|false
    {
        if ($request->expectsJson()) {
            return false;
        }

        return redirect()->route('meeting-quota.checkout.select')->with('error', $this->getMessage());
    }
}
