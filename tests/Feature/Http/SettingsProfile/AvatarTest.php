<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile;

use App\Models\User;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * アイコン画像のアップロード / 差し替え / 削除。
 */
class AvatarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    private function upload(User $user, UploadedFile $file)
    {
        return $this->actingAs($user)->post(route('settings.avatar.store'), ['avatar' => $file]);
    }

    private function storedPath(User $user): string
    {
        return 'avatars/'.basename((string) $user->refresh()->avatar_url);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function allowedNames(): array
    {
        return ['png' => ['a.png'], 'jpg' => ['a.jpg'], 'jpeg' => ['a.jpeg'], 'webp' => ['a.webp']];
    }

    /**
     * @dataProvider allowedNames
     */
    public function test_allowed_formats_are_stored(string $name): void
    {
        $user = User::factory()->student()->create();

        $this->upload($user, UploadedFile::fake()->image($name, 3000, 2000))
            ->assertRedirect(route('settings.profile.edit'))
            ->assertSessionHas('success');

        $path = $this->storedPath($user);
        Storage::disk('public')->assertExists($path);
        $this->assertSame(Storage::disk('public')->url($path), $user->avatar_url);
    }

    public function test_graduated_student_can_upload_and_delete(): void
    {
        $user = User::factory()->student()->graduated()->create();

        $this->upload($user, UploadedFile::fake()->image('a.png'))->assertSessionHas('success');
        $this->actingAs($user->refresh())->delete(route('settings.avatar.destroy'))->assertSessionHas('success');
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: bool}>
     */
    public static function rejectedOrAccepted(): array
    {
        return [
            '2MBちょうど' => ['a.png', 2048, true],
            '2MB超' => ['a.png', 2049, false],
            'gif' => ['a.gif', 10, false],
        ];
    }

    /**
     * @dataProvider rejectedOrAccepted
     */
    public function test_size_and_format_limits(string $name, int $kilobytes, bool $valid): void
    {
        $user = User::factory()->student()->create();

        $response = $this->upload($user, UploadedFile::fake()->image($name)->size($kilobytes));

        $valid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('avatar');
        $this->assertSame($valid, $user->refresh()->avatar_url !== null);
    }

    public function test_pdf_and_empty_submission_are_rejected(): void
    {
        $user = User::factory()->student()->create();

        $this->upload($user, UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'))->assertSessionHasErrors('avatar');
        $this->actingAs($user)->post(route('settings.avatar.store'), [])->assertSessionHasErrors('avatar');
    }

    public function test_replacing_removes_the_old_file(): void
    {
        $user = User::factory()->student()->create();
        $this->upload($user, UploadedFile::fake()->image('a.png'));
        $old = $this->storedPath($user);

        $this->upload($user, UploadedFile::fake()->image('b.png'));

        Storage::disk('public')->assertMissing($old);
        Storage::disk('public')->assertExists($this->storedPath($user));
    }

    public function test_delete_removes_file_and_clears_url_only_for_oneself(): void
    {
        $user = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        $this->upload($user, UploadedFile::fake()->image('a.png'));
        $this->upload($other, UploadedFile::fake()->image('b.png'));
        $path = $this->storedPath($user);

        $this->actingAs($user->refresh())->delete(route('settings.avatar.destroy'))
            ->assertRedirect(route('settings.profile.edit'));

        $this->assertNull($user->refresh()->avatar_url);
        Storage::disk('public')->assertMissing($path);
        Storage::disk('public')->assertExists($this->storedPath($other));
    }

    public function test_delete_without_avatar_does_not_fail(): void
    {
        $user = User::factory()->student()->create(['avatar_url' => null]);

        $this->actingAs($user)->delete(route('settings.avatar.destroy'))->assertSessionHas('success');
    }

    public function test_initial_and_delete_button_without_avatar(): void
    {
        $user = User::factory()->student()->create(['name' => '山田太郎', 'avatar_url' => null]);

        $this->actingAs($user)->get(route('settings.profile.edit'))
            ->assertSee('山田太郎 のアバター')
            ->assertDontSee('画像を削除する');
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->post(route('settings.avatar.store'))->assertRedirect(route('login'));
        $this->delete(route('settings.avatar.destroy'))->assertRedirect(route('login'));
    }

    public function test_seeder_creates_users_with_and_without_avatar(): void
    {
        $this->seed(UserSeeder::class);

        $coach = User::where('email', 'coach@certify-lms.test')->firstOrFail();
        Storage::disk('public')->assertExists($this->storedPath($coach));
        $this->assertNull(User::where('email', 'student@certify-lms.test')->firstOrFail()->avatar_url);
    }
}
