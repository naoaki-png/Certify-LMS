<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentNote;

use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;

/**
 * コーチメモの追加。作成者はログイン中のユーザーで固定する。
 */
final class StoreAction
{
    /**
     * @param array{body: string} $validated
     */
    public function __invoke(Enrollment $enrollment, User $author, array $validated): EnrollmentNote
    {
        $note = $enrollment->notes()->make($validated);
        $note->author()->associate($author);
        $note->save();

        return $note;
    }
}
