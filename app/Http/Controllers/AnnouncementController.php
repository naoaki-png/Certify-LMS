<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Requests\Announcement\StoreRequest;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\User;
use App\UseCases\Announcement\IndexAction;
use App\UseCases\Announcement\StoreAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * 管理者お知らせの配信と履歴の閲覧。
 */
class AnnouncementController extends Controller
{
    public function index(IndexAction $action): View
    {
        $this->authorize('viewAny', Announcement::class);

        return view('announcement.management.index', ['announcements' => $action()]);
    }

    public function create(): View
    {
        $this->authorize('create', Announcement::class);

        return view('announcement.management.create', [
            'certifications' => Certification::query()->orderBy('name')->get(['id', 'name']),
            'students' => User::query()
                ->where('role', UserRole::Student)
                ->where('status', UserStatus::InProgress)
                ->orderBy('name')
                ->get(['id', 'name', 'email']),
        ]);
    }

    public function store(StoreRequest $request, StoreAction $action): RedirectResponse
    {
        $announcement = $action($request->user(), $request->validated());

        if ($announcement === null) {
            return redirect()
                ->route('admin.announcements.index')
                ->with('error', '同じ内容のお知らせを直前に配信したため、今回は配信していません。');
        }

        return redirect()
            ->route('admin.announcements.show', $announcement)
            ->with('success', "お知らせを {$announcement->dispatched_count} 件配信しました。");
    }

    public function show(Announcement $announcement): View
    {
        $this->authorize('view', $announcement);

        return view('announcement.management.show', [
            'announcement' => $announcement->load(['targetCertification', 'targetUser', 'createdBy']),
        ]);
    }
}
