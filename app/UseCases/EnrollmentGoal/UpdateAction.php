<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentGoal;

use App\Models\EnrollmentGoal;
use Illuminate\Support\Facades\DB;

/**
 * 個人目標の編集ユースケース。更新するのはタイトル・詳細・目標期日だけで、達成日時は変えない
 * (`achieved_at` は `$fillable` に無く、入力にも含めない)。
 */
final class UpdateAction
{
    /**
     * @param array{title: string, description?: ?string, target_date?: ?string} $validated EnrollmentGoal/UpdateRequest::rules() で検証済
     */
    public function __invoke(EnrollmentGoal $goal, array $validated): EnrollmentGoal
    {
        DB::transaction(fn () => $goal->update($validated));

        return $goal;
    }
}
