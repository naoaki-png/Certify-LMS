<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 設定画面の表示と、プロフィール(氏名 / 自己紹介 / 固定面談 URL)の更新。
 */
class ProfileTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function accounts(): array
    {
        return [
            '受講生' => ['student', 'inProgress'],
            'コーチ' => ['coach', 'inProgress'],
            '管理者' => ['admin', 'inProgress'],
            '修了済の受講生' => ['student', 'graduated'],
        ];
    }

    /**
     * @dataProvider accounts
     */
    public function test_every_account_can_view_and_update_the_profile(string $role, string $status): void
    {
        $user = User::factory()->{$role}()->{$status}()->create();

        $this->actingAs($user)->get(route('settings.profile.edit'))
            ->assertOk()
            ->assertSee($user->email);

        $this->actingAs($user)->patch(route('settings.profile.update'), ['name' => '新しい名前', 'bio' => '自己紹介'])
            ->assertRedirect(route('settings.profile.edit'))
            ->assertSessionHas('success');

        $user->refresh();
        $this->assertSame('新しい名前', $user->name);
        $this->assertSame('自己紹介', $user->bio);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('settings.profile.edit'))->assertRedirect(route('login'));
        $this->patch(route('settings.profile.update'), ['name' => 'x'])->assertRedirect(route('login'));
    }

    public function test_tab_query_switches_the_form(): void
    {
        $user = User::factory()->student()->create();

        $this->actingAs($user)->get(route('settings.profile.edit', ['tab' => 'password']))
            ->assertSee(route('settings.password.update'));
        $this->actingAs($user)->get(route('settings.profile.edit', ['tab' => 'xxx']))
            ->assertSee(route('settings.avatar.store'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: ?string}>
     */
    public static function profileInputs(): array
    {
        return [
            '氏名が未入力' => [['name' => ''], 'name'],
            '氏名が半角と全角の空白だけ' => [['name' => " \u{3000} "], 'name'],
            '氏名が50文字' => [['name' => str_repeat('あ', 50)], null],
            '氏名が51文字' => [['name' => str_repeat('あ', 51)], 'name'],
            '自己紹介が未入力' => [['name' => 'a', 'bio' => ''], null],
            '自己紹介が1000文字' => [['name' => 'a', 'bio' => str_repeat('あ', 1000)], null],
            '自己紹介が1001文字' => [['name' => 'a', 'bio' => str_repeat('あ', 1001)], 'bio'],
            '改行を含めて1000文字' => [['name' => 'a', 'bio' => str_repeat('あ', 499)."\r\n".str_repeat('あ', 500)], null],
        ];
    }

    /**
     * @dataProvider profileInputs
     *
     * @param array<string, mixed> $input
     */
    public function test_profile_input_boundaries(array $input, ?string $errorKey): void
    {
        $user = User::factory()->student()->create();

        $response = $this->actingAs($user)->patch(route('settings.profile.update'), $input);

        $errorKey === null
            ? $response->assertSessionHasNoErrors()
            : $response->assertSessionHasErrors($errorKey);
    }

    public function test_same_name_as_another_user_is_allowed(): void
    {
        User::factory()->create(['name' => '同じ名前']);
        $user = User::factory()->student()->create();

        $this->actingAs($user)->patch(route('settings.profile.update'), ['name' => '同じ名前'])
            ->assertSessionHasNoErrors();
    }

    public function test_only_own_name_and_bio_change(): void
    {
        $user = User::factory()->student()->create();
        $other = User::factory()->student()->create(['name' => '他人']);
        $email = $user->email;

        $this->actingAs($user)->patch(route('settings.profile.update'), [
            'name' => '本人',
            'id' => $other->id,
            'email' => 'changed@example.com',
            'role' => 'admin',
            'status' => 'graduated',
        ]);

        $user->refresh();
        $this->assertSame($email, $user->email);
        $this->assertSame('student', $user->role->value);
        $this->assertSame('in_progress', $user->status->value);
        $this->assertSame('他人', $other->refresh()->name);
    }

    public function test_default_fortify_profile_route_is_not_available(): void
    {
        $user = User::factory()->student()->create();

        $this->actingAs($user)->put('/user/profile-information', ['name' => 'x', 'email' => 'changed@example.com'])
            ->assertNotFound();
    }

    public function test_meeting_url_field_is_shown_only_to_coach(): void
    {
        foreach (['coach' => true, 'student' => false, 'admin' => false] as $role => $visible) {
            $response = $this->actingAs(User::factory()->{$role}()->create())->get(route('settings.profile.edit'));

            $visible ? $response->assertSee('name="meeting_url"', false) : $response->assertDontSee('name="meeting_url"', false);
        }
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function meetingUrls(): array
    {
        $base = 'https://example.com/';

        return [
            'https' => ['https://meet.google.com/abc', true],
            'http' => ['http://example.com/room', true],
            '500文字' => [$base.str_repeat('a', 500 - strlen($base)), true],
            '501文字' => [$base.str_repeat('a', 501 - strlen($base)), false],
            'URLでない' => ['会議室', false],
        ];
    }

    /**
     * @dataProvider meetingUrls
     */
    public function test_coach_meeting_url_validation(string $url, bool $valid): void
    {
        $coach = User::factory()->coach()->create(['meeting_url' => null]);

        $response = $this->actingAs($coach)->patch(route('settings.profile.update'), ['name' => 'a', 'meeting_url' => $url]);

        $valid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('meeting_url');
        $this->assertSame($valid ? $url : null, $coach->refresh()->meeting_url);
    }

    public function test_coach_can_clear_meeting_url(): void
    {
        $coach = User::factory()->coach()->create(['meeting_url' => 'https://example.com/room']);

        $this->actingAs($coach)->patch(route('settings.profile.update'), ['name' => 'a', 'meeting_url' => ''])
            ->assertSessionHasNoErrors();

        $this->assertNull($coach->refresh()->meeting_url);
    }

    public function test_meeting_url_from_non_coach_is_ignored(): void
    {
        foreach (['student', 'admin'] as $role) {
            $user = User::factory()->{$role}()->create();

            $this->actingAs($user)->patch(route('settings.profile.update'), ['name' => 'a', 'meeting_url' => 'URLでない'])
                ->assertSessionHasNoErrors();

            $this->assertNull($user->refresh()->meeting_url);
        }
    }
}
