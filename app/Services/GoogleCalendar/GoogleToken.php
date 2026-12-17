<?php

declare(strict_types=1);

namespace App\Services\GoogleCalendar;

use Carbon\Carbon;

/**
 * 認可コードの交換で受け取ったトークンと、プライマリカレンダーの ID。
 */
final class GoogleToken
{
    public function __construct(
        public readonly string $accessToken,
        public readonly string $refreshToken,
        public readonly Carbon $expiresAt,
        public readonly string $calendarId,
    ) {}
}
