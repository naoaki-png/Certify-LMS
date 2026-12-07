<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Announcement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Announcement::class);
    }

    /**
     * 配信対象の種類に対応しない欄に値があれば、意図しない配信を防ぐためエラーにする。
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $type = $this->input('target_type');

        return [
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:5000'],
            'target_type' => ['required', Rule::enum(AnnouncementTargetType::class)],
            'target_certification_id' => $type === AnnouncementTargetType::Certification->value
                ? ['required', 'string', Rule::exists('certifications', 'id')]
                : ['prohibited'],
            'target_user_id' => $type === AnnouncementTargetType::User->value
                ? ['required', 'string', Rule::exists('users', 'id')
                    ->where('role', UserRole::Student->value)
                    ->where('status', UserStatus::InProgress->value)
                    ->whereNull('deleted_at')]
                : ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'title' => 'タイトル',
            'body' => '本文',
            'target_type' => '配信対象',
            'target_certification_id' => '対象資格',
            'target_user_id' => '対象受講生',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'target_certification_id.prohibited' => '対象資格は、配信対象が「資格指定」の場合だけ選択してください。',
            'target_user_id.prohibited' => '対象受講生は、配信対象が「ユーザー指定」の場合だけ選択してください。',
            'target_user_id.exists' => '対象受講生には、受講中の受講生を選択してください。',
        ];
    }

    /**
     * ブラウザは改行を CRLF で送るため、画面の文字数と数え方が合うように LF にそろえる。
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge(['body' => str_replace("\r\n", "\n", $this->input('body'))]);
        }
    }
}
