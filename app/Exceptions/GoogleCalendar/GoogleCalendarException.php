<?php

declare(strict_types=1);

namespace App\Exceptions\GoogleCalendar;

use RuntimeException;

/**
 * Google カレンダーとの通信の失敗(タイムアウト・Google 側のエラーなど)。
 * 面談機能は止めず、呼び出し側でログに残して未連携と同じ動きにする。
 */
class GoogleCalendarException extends RuntimeException {}
