<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Section;
use App\UseCases\LearningSession\StartAction;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 教材 Section 閲覧時に LearningSession をサーバ側で自動開始するミドルウェア。
 *
 * 別 Section へ遷移するたびに旧 open セッションを閉じて新規開始する「自動切替」の副作用を担う。
 * Controller が描画を終えた後に実行し、応答が成功 (2xx) のときだけ開始する。
 * 404 / 403 など閲覧できない応答では、セッションを作らず、受講生の open セッションも閉じない。
 * 失敗は閲覧の妨げにしないため例外吸収してログのみ残す
 * (残骸 open は learning:close-stale-sessions Schedule Command で後追い回収する)。
 */
final class StartLearningSession
{
    public function __construct(
        private readonly StartAction $startSession,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Laravel は Controller の例外 (404 / 403) を応答に変えてここへ戻すため、応答の状態を見て除外する。
        if (! $response->isSuccessful()) {
            return $response;
        }

        $section = $request->route('section');
        $user = $request->user();

        if ($section instanceof Section && $user !== null) {
            try {
                ($this->startSession)($user, $section);
            } catch (\Throwable $exception) {
                Log::warning('LearningSession auto-start failed', [
                    'user_id' => $user->id,
                    'section_id' => $section->id,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        return $response;
    }
}
