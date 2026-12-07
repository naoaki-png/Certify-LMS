<?php

declare(strict_types=1);

namespace App\Http\Requests\Profile;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;

/**
 * プロフィール更新リクエスト。固定面談 URL はコーチだけが扱う。
 * コーチ以外が送っても検証せず、validated() にも含めないので保存されない。
 */
class UpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:50'],
            'bio' => ['nullable', 'string', 'max:1000'],
        ];

        if ($this->user()->role === UserRole::Coach) {
            $rules['meeting_url'] = ['nullable', 'string', 'url', 'max:500'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => '氏名を入力してください。',
            'name.max' => '氏名は50文字以内で入力してください。',
            'bio.max' => '自己紹介は1000文字以内で入力してください。',
            'meeting_url.url' => '固定面談 URL を正しい形式で入力してください。',
            'meeting_url.max' => '固定面談 URL は500文字以内で入力してください。',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => '氏名',
            'bio' => '自己紹介',
            'meeting_url' => '固定面談 URL',
        ];
    }

    /**
     * ブラウザは改行を CRLF で送るため、画面の文字数制限と数え方を揃える。
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('bio'))) {
            $this->merge(['bio' => str_replace("\r\n", "\n", $this->input('bio'))]);
        }
    }
}
