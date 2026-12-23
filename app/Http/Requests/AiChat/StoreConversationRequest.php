<?php

declare(strict_types=1);

namespace App\Http\Requests\AiChat;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;

/**
 * AI 相談の会話を始めるリクエスト。教材(section_id)と最初の質問(message)は任意。
 */
class StoreConversationRequest extends FormRequest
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
            'section_id' => ['nullable', 'string'],
            'message' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['section_id' => '教材', 'message' => '最初の質問'];
    }
}
