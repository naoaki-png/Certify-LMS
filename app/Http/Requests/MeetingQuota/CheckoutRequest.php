<?php

declare(strict_types=1);

namespace App\Http\Requests\MeetingQuota;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 追加面談の購入開始リクエスト。金額と回数は受け取らず、面談パックの値を使う。
 */
class CheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::Student;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'meeting_pack_id' => ['required', 'string', 'exists:meeting_packs,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['meeting_pack_id' => '面談パック'];
    }
}
