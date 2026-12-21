<?php

declare(strict_types=1);

namespace App\Exceptions\Payment;

use RuntimeException;

/**
 * Stripe の決済画面を作れなかった(通信の失敗・キーの未設定・Stripe 側のエラーなど)。
 */
final class StripeCheckoutException extends RuntimeException {}
