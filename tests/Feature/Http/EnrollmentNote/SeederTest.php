<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentNote;

use App\Models\EnrollmentNote;
use App\Models\User;
use Database\Seeders\CertificationCategorySeeder;
use Database\Seeders\CertificationSeeder;
use Database\Seeders\EnrollmentSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * コーチメモの初期データ。
 */
class SeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_notes_by_several_authors(): void
    {
        Storage::fake('public');
        Storage::fake('private');

        $this->seed([UserSeeder::class, CertificationCategorySeeder::class, CertificationSeeder::class, EnrollmentSeeder::class]);

        $this->assertGreaterThanOrEqual(3, EnrollmentNote::query()->distinct()->count('author_user_id'));
        $fixed = User::where('email', 'student@certify-lms.test')->firstOrFail();
        $this->assertTrue(EnrollmentNote::whereIn('enrollment_id', $fixed->enrollments()->pluck('id'))->exists());
    }
}
