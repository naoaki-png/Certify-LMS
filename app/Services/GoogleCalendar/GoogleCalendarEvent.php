<?php

declare(strict_types=1);

namespace App\Services\GoogleCalendar;

use Carbon\Carbon;

/**
 * コーチのカレンダーへ登録する面談の予定の中身。
 */
final class GoogleCalendarEvent
{
    public function __construct(
        public readonly string $summary,
        public readonly string $description,
        public readonly ?string $location,
        public readonly Carbon $start,
        public readonly Carbon $end,
    ) {}
}
