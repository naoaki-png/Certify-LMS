<?php

declare(strict_types=1);

namespace App\Http\Requests\EnrollmentNote;

/**
 * コーチメモの更新リクエスト。検証内容は追加と同じで、認可だけが対象のメモに対する判定になる。
 */
class UpdateRequest extends StoreRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('note')) ?? false;
    }
}
