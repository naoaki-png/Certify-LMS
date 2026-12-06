<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\EnrollmentGoalFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 受講登録(Enrollment)単位の個人学習目標。受講生本人だけが作成・編集・削除・達成マークでき、
 * コーチ(担当資格)と管理者は閲覧のみ。
 *
 * `achieved_at` が入っていれば達成済み。通常の編集では変えないよう `$fillable` に含めず、
 * 達成 / 達成解除の UseCase だけが書き換える。
 *
 * 関連: Enrollment(親。物理削除時は cascade で一緒に消える)
 * scope: displayOrder()(一覧の表示順)
 */
class EnrollmentGoal extends Model
{
    /** @use HasFactory<EnrollmentGoalFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'title',
        'description',
        'target_date',
    ];

    protected $casts = [
        'target_date' => 'date',
        'achieved_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function isAchieved(): bool
    {
        return $this->achieved_at !== null;
    }

    /**
     * 一覧の表示順。
     *
     * 1. 未達成を先、達成済みを後
     * 2. 未達成の中は目標期日の近い順(期日なしは期日ありの後ろ)
     * 3. 同じ条件なら作成日時の新しい順
     * 達成済みの中は、達成日時の新しい順(必須ではないが、揃えておく)
     *
     * @param Builder<EnrollmentGoal> $query
     *
     * @return Builder<EnrollmentGoal>
     */
    public function scopeDisplayOrder(Builder $query): Builder
    {
        return $query
            ->orderByRaw('CASE WHEN achieved_at IS NULL THEN 0 ELSE 1 END')
            ->orderByRaw('CASE WHEN achieved_at IS NULL AND target_date IS NULL THEN 1 ELSE 0 END')
            ->orderByRaw('CASE WHEN achieved_at IS NULL THEN target_date END')
            ->orderByRaw('CASE WHEN achieved_at IS NOT NULL THEN achieved_at END DESC')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }
}
