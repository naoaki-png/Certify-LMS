<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

/**
 * 本人のパスワード変更。検証と更新は Fortify の契約(UpdateUserPassword)に任せ、
 * 成功・失敗のどちらもパスワードタブに戻す。
 */
class PasswordController extends Controller
{
    public function update(Request $request, UpdatesUserPasswords $updater): RedirectResponse
    {
        $passwordTab = route('settings.profile.edit', ['tab' => 'password']);

        try {
            $updater->update(
                $request->user(),
                $request->only(['current_password', 'password', 'password_confirmation']),
            );
        } catch (ValidationException $e) {
            throw $e->redirectTo($passwordTab);
        }

        // Sanctum の Cookie 認証は、セッションに控えたパスワードのハッシュが変わるとログアウトさせる。
        // 変更した本人のこのセッションは続けられるよう、控えを新しくする(他の端末はログアウトになる)。
        $request->session()->put('password_hash_web', $request->user()->getAuthPassword());

        return redirect($passwordTab)->with('success', 'パスワードを変更しました。');
    }
}
