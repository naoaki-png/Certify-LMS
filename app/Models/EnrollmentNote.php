<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\EnrollmentNoteFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 受講登録(Enrollment)単位のコーチメモ。担当コーチと管理者の業務記録。
 *
 * 作成者(`author_user_id`)は後から書き換えないので `$fillable` に含めない。
 *
 * 関連: Enrollment(親。物理削除時は cascade で一緒に消える)/ User(作成者。退会済みも名前を出す)
 */
class EnrollmentNote extends Model
{
    /** @use HasFactory<EnrollmentNoteFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'body',
    ];

    /**
     * 一覧ではメモごとに認可(担当コーチか)を判定するので、件数分のクエリにならないようまとめて読む。
     */
    protected $with = [
        'enrollment.certification.coaches',
    ];

    /**
     * 論理削除された受講登録の詳細も開けるため、削除済みも含めて引く。
     *
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id')->withTrashed();
    }
}
