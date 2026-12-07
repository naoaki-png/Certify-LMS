<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Notification\IndexRequest;
use App\Services\Notification\NotificationTargetResolver;
use App\UseCases\Notification\IndexAction;
use App\UseCases\Notification\MarkAllAsReadAction;
use App\UseCases\Notification\MarkAsReadAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\View\View;

/**
 * 通知(アプリ内)の一覧・詳細・既読化。認証だけを要件とし、`active-learning` は付けない
 * (受講終了・退会済みも一覧は開ける。管理者は 0 件の一覧になる)。
 */
class NotificationController extends Controller
{
    public function index(IndexRequest $request, IndexAction $action): View|RedirectResponse
    {
        $tab = $request->validated('tab') ?? 'all';
        $result = $action($request->user(), $tab);

        // タブのリンクは現在のページ番号を引き継ぐ。2 ページ目から件数の少ないタブへ切り替えると、
        // 存在しないページ(0 件表示)になるので、最終ページへ寄せる。
        $notifications = $result['notifications'];
        if ($notifications->isEmpty() && $notifications->currentPage() > 1) {
            return redirect()->route('notifications.index', array_filter([
                'tab' => $tab,
                'page' => $notifications->lastPage() > 1 ? $notifications->lastPage() : null,
            ]));
        }

        return view('notifications.index', $result + ['tab' => $tab]);
    }

    public function show(DatabaseNotification $notification, MarkAsReadAction $action): View
    {
        $this->authorize('view', $notification);

        // 一覧を経由せず直接開いた場合(メールのリンクなど)も既読にする。
        $action($notification);

        return view('notifications.show', ['notification' => $notification]);
    }

    public function markAsRead(
        DatabaseNotification $notification,
        MarkAsReadAction $action,
        NotificationTargetResolver $resolver,
    ): RedirectResponse {
        $this->authorize('markAsRead', $notification);

        $action($notification);

        $url = $resolver->resolve($notification);

        return $url !== null
            ? redirect()->to($url)
            : redirect()->route('notifications.index');
    }

    public function markAllAsRead(Request $request, MarkAllAsReadAction $action): RedirectResponse
    {
        $action($request->user());

        return redirect()->route('notifications.index');
    }
}
