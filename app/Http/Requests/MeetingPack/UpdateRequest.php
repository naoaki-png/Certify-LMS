<?php

declare(strict_types=1);

namespace App\Http\Requests\MeetingPack;

/**
 * 面談パック編集リクエスト。入力ルールは新規作成と同じ(状態はこのフォームでは変更しない)。
 * 認可は Controller 側で `update` を確認するため、ここでは admin 判定のみ。
 */
class UpdateRequest extends StoreRequest
{
    public function authorize(): bool
    {
        $plan = $this->route('plan');

        return $plan !== null && ($this->user()?->can('update', $plan) ?? false);
    }
}
