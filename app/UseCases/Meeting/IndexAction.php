<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Models\Meeting;
use App\Models\User;
use App\Services\MeetingQuotaService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * 受講生本人の面談一覧のデータを準備する Action。
 *
 * filter は upcoming(既定)/ past / all。並び順はいずれも予定日時の降順で 20 件ずつ。
 * 画面上部に出す残面談回数もあわせて返す。
 */
final class IndexAction
{
    public const PER_PAGE = 20;

    public function __construct(
        private readonly MeetingQuotaService $meetingQuota,
    ) {}

    /**
     * @return array{
     *     meetings: LengthAwarePaginator<int, Meeting>,
     *     filter: string,
     *     meetingsRemaining: int,
     * }
     */
    public function __invoke(User $student, ?string $filter): array
    {
        $filter ??= 'upcoming';

        $query = Meeting::query()
            ->with(['enrollment.certification', 'coach'])
            ->forStudent($student)
            ->orderByDesc('scheduled_at');

        $meetings = match ($filter) {
            'past' => $query->past()->paginate(self::PER_PAGE),
            'all' => $query->paginate(self::PER_PAGE),
            default => $query->upcoming()->paginate(self::PER_PAGE),
        };

        return [
            'meetings' => $meetings,
            'filter' => $filter,
            'meetingsRemaining' => $this->meetingQuota->remaining($student),
        ];
    }
}
