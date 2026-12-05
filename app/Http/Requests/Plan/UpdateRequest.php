<?php

declare(strict_types=1);

namespace App\Http\Requests\Plan;

/**
 * プラン編集リクエスト。入力ルールは新規作成と同じ(状態はこのフォームでは変更しない)。
 * 認可は対象のプランに対する `update` を確認する。
 */
class UpdateRequest extends StoreRequest
{
    public function authorize(): bool
    {
        $plan = $this->route('plan');

        return $plan !== null && ($this->user()?->can('update', $plan) ?? false);
    }
}
