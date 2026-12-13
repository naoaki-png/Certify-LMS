<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Models\Meeting;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * コーチ宛の面談一覧のデータを準備する Action。担当受講生 / 受講登録での絞り込みに対応する。
 *
 * 並び順: upcoming(既定)は次の面談を一番上に置く昇順、past / all は直近の活動を一番上に置く降順。
 */
final class IndexAsCoachAction
{
    public const PER_PAGE = 20;

    /**
     * @param array{filter?: ?string, student?: ?string, enrollment?: ?string} $filters Meeting/IndexAsCoachRequest::rules() で検証済
     *
     * @return array{
     *     meetings: LengthAwarePaginator<int, Meeting>,
     *     filter: string,
     *     studentFilter: ?string,
     *     enrollmentFilter: ?string,
     * }
     */
    public function __invoke(User $coach, array $filters): array
    {
        $filter = $filters['filter'] ?? 'upcoming';
        $studentId = $filters['student'] ?? null;
        $enrollmentId = $filters['enrollment'] ?? null;

        $query = Meeting::query()
            ->with(['enrollment.certification', 'student'])
            ->forCoach($coach)
            ->when($studentId, fn ($q, $id) => $q->where('student_id', $id))
            ->when($enrollmentId, fn ($q, $id) => $q->where('enrollment_id', $id));

        $meetings = match ($filter) {
            'past' => $query->past()->orderByDesc('scheduled_at')->paginate(self::PER_PAGE),
            'all' => $query->orderByDesc('scheduled_at')->paginate(self::PER_PAGE),
            default => $query->upcoming()->orderBy('scheduled_at')->paginate(self::PER_PAGE),
        };

        return [
            'meetings' => $meetings,
            'filter' => $filter,
            'studentFilter' => $studentId,
            'enrollmentFilter' => $enrollmentId,
        ];
    }
}
