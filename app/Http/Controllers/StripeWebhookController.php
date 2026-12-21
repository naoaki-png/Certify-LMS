<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Stripe\StripeWebhookVerifier;
use App\UseCases\StripeWebhook\HandleAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Stripe からの通知(Webhook)の受け取り口。ログインも CSRF トークンも無いため、署名だけで正当性を確かめる。
 *
 * 署名が不正なら 400。処理中の例外は捕まえずに 500 とし、Stripe の再送に任せる。
 */
class StripeWebhookController extends Controller
{
    public function handle(Request $request, StripeWebhookVerifier $verifier, HandleAction $action): JsonResponse
    {
        $event = $verifier->verify($request->getContent(), (string) $request->header('Stripe-Signature'));

        $action($event);

        return response()->json(['received' => true]);
    }
}
