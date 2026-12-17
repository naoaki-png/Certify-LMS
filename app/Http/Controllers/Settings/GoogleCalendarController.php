<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Http\Controllers\Controller;
use App\Services\Contracts\GoogleCalendarClientContract;
use App\UseCases\GoogleCalendar\ConnectAction;
use App\UseCases\GoogleCalendar\DisconnectAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * コーチの Google カレンダー連携(S-A-01)。入口は面談設定タブ。`role:coach` middleware で他ロールは 403。
 *
 * - redirect: state を作ってセッションに保存し、Google の同意画面へ送る
 * - callback: state を照合してから認可コードをトークンに交換し、連携情報を保存する
 * - destroy: 連携情報を削除する(Google 側に登録済みの予定は残す)
 */
class GoogleCalendarController extends Controller
{
    private const SESSION_KEY = 'google_calendar_oauth';

    private const DEFAULT_REDIRECT_PATH = '/settings/availability';

    public function redirect(Request $request, GoogleCalendarClientContract $client): RedirectResponse
    {
        $state = Str::random(40);

        $request->session()->put(self::SESSION_KEY, [
            'state' => $state,
            'redirect_path' => $this->safeRedirectPath($request->query('redirect_path')),
        ]);

        return redirect()->away($client->authorizationUrl($state));
    }

    public function callback(Request $request, ConnectAction $action): RedirectResponse
    {
        // state は 1 回使ったら捨てる(同じ callback URL を使い回せないようにする)
        $oauth = $request->session()->pull(self::SESSION_KEY);
        $state = $request->query('state');

        // 本人がこのセッションで始めた連携か確かめる(なりすまし・CSRF の防止)
        if (! is_array($oauth) || ! is_string($state) || ! hash_equals((string) ($oauth['state'] ?? ''), $state)) {
            return redirect(self::DEFAULT_REDIRECT_PATH)
                ->with('error', 'Google カレンダーとの連携を確認できませんでした。もう一度お試しください。');
        }

        $redirectPath = $oauth['redirect_path'] ?? self::DEFAULT_REDIRECT_PATH;

        // 同意画面で拒否した(Q19)
        if ($request->query('error') !== null) {
            return redirect($redirectPath)->with('info', 'Google カレンダーとの連携をキャンセルしました。');
        }

        $code = $request->query('code');
        if (! is_string($code) || $code === '') {
            return redirect($redirectPath)
                ->with('error', 'Google カレンダーとの連携に失敗しました。もう一度お試しください。');
        }

        try {
            $action($request->user(), $code);
        } catch (GoogleCalendarException $e) {
            Log::warning('Google カレンダーとの連携に失敗しました。', [
                'coach_id' => $request->user()->id,
                'error' => $e->getMessage(),
            ]);

            return redirect($redirectPath)
                ->with('error', 'Google カレンダーとの連携に失敗しました。もう一度お試しください。');
        }

        return redirect($redirectPath)->with('success', 'Google カレンダーと連携しました。');
    }

    public function destroy(Request $request, DisconnectAction $action): RedirectResponse
    {
        $action($request->user());

        return redirect()
            ->route('settings.availability.index')
            ->with('success', 'Google カレンダーとの連携を解除しました。');
    }

    /**
     * 連携後の戻り先は、このサイト内のパスだけ許す(オープンリダイレクトの防止)。
     * 「/」で始まり、「//」や「/\」で始まらない(別のホストとして解釈されない)パスでなければ既定の戻り先にする。
     */
    private function safeRedirectPath(mixed $path): string
    {
        if (! is_string($path)
            || ! str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
        ) {
            return self::DEFAULT_REDIRECT_PATH;
        }

        return $path;
    }
}
