<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\EnrollmentGoal\StoreRequest;
use App\Http\Requests\EnrollmentGoal\UpdateRequest;
use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\UseCases\EnrollmentGoal\DestroyAction;
use App\UseCases\EnrollmentGoal\MarkAchievedAction;
use App\UseCases\EnrollmentGoal\StoreAction;
use App\UseCases\EnrollmentGoal\UnmarkAchievedAction;
use App\UseCases\EnrollmentGoal\UpdateAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * 個人目標(受講登録配下)の Controller。目標の一覧と追加フォームは受講登録詳細の中に出すため、
 * 一覧・単独の詳細画面は持たない。操作はすべて受講生本人のみ(認可は Policy / FormRequest)。
 * どの操作のあとも受講登録詳細に戻り、成功メッセージを出す。
 */
class EnrollmentGoalController extends Controller
{
    public function store(Enrollment $enrollment, StoreRequest $request, StoreAction $action): RedirectResponse
    {
        $action($enrollment, $request->validated());

        return $this->backToEnrollment($enrollment->id, '目標を追加しました。');
    }

    public function edit(EnrollmentGoal $goal): View
    {
        $this->authorize('update', $goal);

        return view('enrollment-goal.edit', ['goal' => $goal]);
    }

    public function update(EnrollmentGoal $goal, UpdateRequest $request, UpdateAction $action): RedirectResponse
    {
        $action($goal, $request->validated());

        return $this->backToEnrollment($goal->enrollment_id, '目標を更新しました。');
    }

    public function destroy(EnrollmentGoal $goal, DestroyAction $action): RedirectResponse
    {
        $this->authorize('delete', $goal);

        $action($goal);

        return $this->backToEnrollment($goal->enrollment_id, '目標を削除しました。');
    }

    public function markAchieved(EnrollmentGoal $goal, MarkAchievedAction $action): RedirectResponse
    {
        $this->authorize('markAchieved', $goal);

        $action($goal);

        return $this->backToEnrollment($goal->enrollment_id, '目標を達成にしました。');
    }

    public function unmarkAchieved(EnrollmentGoal $goal, UnmarkAchievedAction $action): RedirectResponse
    {
        $this->authorize('unmarkAchieved', $goal);

        $action($goal);

        return $this->backToEnrollment($goal->enrollment_id, '目標を未達成に戻しました。');
    }

    private function backToEnrollment(string $enrollmentId, string $message): RedirectResponse
    {
        return redirect()
            ->route('enrollments.show', $enrollmentId)
            ->with('success', $message);
    }
}
