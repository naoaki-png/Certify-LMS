<?php

declare(strict_types=1);

namespace App\Exceptions\GoogleCalendar;

/**
 * アクセストークンの更新に失敗した(連携が取り消された・リフレッシュトークンが無効になったなど)。
 * コーチに再連携してもらうまで、そのコーチは未連携と同じ動きにする。
 */
class GoogleCalendarReauthorizationRequiredException extends GoogleCalendarException {}
