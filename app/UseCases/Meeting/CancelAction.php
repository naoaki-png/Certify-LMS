<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Exceptions\Mentoring\MeetingAlreadyStartedException;
use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendar\GoogleCalendarService;
use App\Services\Notification\NotificationService;
use App\UseCases\MeetingQuota\RefundQuotaAction;
use Illuminate\Support\Facades\DB;

/**
 * 当事者(受講生 or コーチ)による面談キャンセルのユースケース。認可は呼び出し側(Controller の Policy)で済ませる。
 *
 * reserved かつ開始前の面談だけキャンセルできる。同時にキャンセルされても二重に返却しないよう、
 * 対象行をロックして状態を確かめ直してから更新し、消費済みの面談回数 1 回分を受講生へ返却する。
 * 相手方への通知は、トランザクションが確定した後に行う(通知に失敗してもキャンセルは取り消さない)。
 * コーチの Google カレンダーに登録した予定の削除も、確定した後に行う(失敗してもキャンセルは取り消さない)。
 */
final class CancelAction
{
    public function __construct(
        private readonly RefundQuotaAction $refundAction,
        private readonly NotificationService $notifications,
        private readonly GoogleCalendarService $googleCalendar,
    ) {}

    /**
     * @throws MeetingStatusTransitionException reserved 以外の面談
     * @throws MeetingAlreadyStartedException 開始時刻を過ぎた面談
     */
    public function __invoke(Meeting $meeting, User $actor): Meeting
    {
        DB::transaction(function () use ($meeting, $actor) {
            $locked = Meeting::query()->whereKey($meeting->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== MeetingStatus::Reserved) {
                throw MeetingStatusTransitionException::forCancel();
            }

            if ($locked->scheduled_at->lessThanOrEqualTo(now())) {
                throw new MeetingAlreadyStartedException;
            }

            $locked->update([
                'status' => MeetingStatus::Canceled->value,
                'canceled_by_user_id' => $actor->id,
                'canceled_at' => now(),
            ]);

            // 返却先は、キャンセルした人ではなく面談の受講生。キャンセルと同一トランザクションで行う。
            ($this->refundAction)($locked->student, $locked->id);
        });

        $canceled = $meeting->fresh();

        // キャンセルのトランザクションが確定した後に、Google の予定を削除し、相手方へ通知する。
        $this->googleCalendar->removeMeeting($canceled);
        $this->notifications->meetingCanceled($canceled, $actor);

        return $canceled;
    }
}
