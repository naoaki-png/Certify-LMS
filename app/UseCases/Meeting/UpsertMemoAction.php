<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Models\Meeting;
use App\Models\MeetingMemo;
use Illuminate\Support\Facades\DB;

/**
 * 担当コーチによる面談メモの作成・更新ユースケース。認可は呼び出し側(Meeting/UpsertMemoRequest)で済ませる。
 *
 * reserved / completed の面談にだけメモを残せる(canceled は不可)。1 面談につきメモは 1 件で、2 回目以降は上書きする。
 */
final class UpsertMemoAction
{
    /**
     * @throws MeetingStatusTransitionException canceled の面談
     */
    public function __invoke(Meeting $meeting, string $body): MeetingMemo
    {
        return DB::transaction(function () use ($meeting, $body) {
            if (! in_array($meeting->status, [MeetingStatus::Reserved, MeetingStatus::Completed], true)) {
                throw MeetingStatusTransitionException::forMemo();
            }

            return MeetingMemo::updateOrCreate(
                ['meeting_id' => $meeting->id],
                ['body' => $body],
            );
        });
    }
}
