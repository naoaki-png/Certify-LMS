<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * 設定画面からのパスワード変更。
 */
class PasswordTest extends TestCase
{
    use RefreshDatabase;

    private function change(User $user, string $current, string $new, ?string $confirmation = null)
    {
        return $this->actingAs($user)->put(route('settings.password.update'), [
            'current_password' => $current,
            'password' => $new,
            'password_confirmation' => $confirmation ?? $new,
        ]);
    }

    public function test_password_can_be_changed(): void
    {
        $user = User::factory()->student()->create();

        $this->change($user, 'password', 'new-pass')
            ->assertRedirect(route('settings.profile.edit', ['tab' => 'password']))
            ->assertSessionHas('success');

        $this->assertTrue(Hash::check('new-pass', $user->refresh()->password));
        $this->assertAuthenticatedAs($user);
    }

    public function test_graduated_student_can_change_password(): void
    {
        $user = User::factory()->student()->graduated()->create();

        $this->change($user, 'password', 'new-password')->assertSessionHas('success');
    }

    public function test_same_password_is_allowed(): void
    {
        $user = User::factory()->student()->create();

        $this->change($user, 'password', 'password')->assertSessionHas('success');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    public static function invalidInputs(): array
    {
        return [
            '現在のパスワードが違う' => ['wrong', 'new-password', 'new-password', 'current_password', '現在のパスワードが正しくありません。'],
            '7文字' => ['password', 'abcdefg', 'abcdefg', 'password', '新しいパスワードは8文字以上で入力してください。'],
            '確認が一致しない' => ['password', 'new-password', 'other-password', 'password', '新しいパスワードが確認用の入力と一致しません。'],
            '確認が未入力' => ['password', 'new-password', '', 'password', '新しいパスワードが確認用の入力と一致しません。'],
        ];
    }

    /**
     * @dataProvider invalidInputs
     */
    public function test_invalid_input_returns_to_password_tab(string $current, string $new, string $confirmation, string $key, string $message): void
    {
        $user = User::factory()->student()->create();

        $this->change($user, $current, $new, $confirmation)
            ->assertRedirect(route('settings.profile.edit', ['tab' => 'password']))
            ->assertSessionHasErrorsIn('updatePassword', [$key => $message]);

        $this->assertTrue(Hash::check('password', $user->refresh()->password));
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->put(route('settings.password.update'), [])->assertRedirect(route('login'));
    }
}
