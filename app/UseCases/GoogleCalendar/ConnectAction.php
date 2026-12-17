<?php

declare(strict_types=1);

namespace App\UseCases\GoogleCalendar;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Models\GoogleCredential;
use App\Models\User;
use App\Services\Contracts\GoogleCalendarClientContract;

/**
 * コーチの Google カレンダー連携を保存するユースケース。
 *
 * 認可コードをトークンに交換し、連携情報を保存する。連携情報はコーチ 1 人につき 1 件なので、
 * すでに連携済み(再連携)なら上書きする。
 */
final class ConnectAction
{
    public function __construct(
        private readonly GoogleCalendarClientContract $client,
    ) {}

    /**
     * @throws GoogleCalendarException 認可コードの交換に失敗した
     */
    public function __invoke(User $coach, string $code): GoogleCredential
    {
        $token = $this->client->exchangeCode($code);

        return GoogleCredential::query()->updateOrCreate(
            ['user_id' => $coach->id],
            [
                'access_token' => $token->accessToken,
                'refresh_token' => $token->refreshToken,
                'expires_at' => $token->expiresAt,
                'calendar_id' => $token->calendarId,
                'connected_at' => now(),
            ],
        );
    }
}
