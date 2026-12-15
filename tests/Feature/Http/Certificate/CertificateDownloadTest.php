<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Certificate;

use App\Models\Certificate;
use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CertificateDownloadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
    }

    public function test_owner_student_can_download_as_attachment(): void
    {
        [$student, $certificate] = $this->certificateWithFile();

        $response = $this->actingAs($student)->get(route('certificates.download', $certificate));

        $response->assertOk();
        $response->assertDownload('certificate-'.$certificate->id.'.pdf');
    }

    public function test_graduated_owner_student_can_download(): void
    {
        $graduated = User::factory()->student()->graduated()->create();
        [, $certificate] = $this->certificateWithFile($graduated);

        $response = $this->actingAs($graduated)->get(route('certificates.download', $certificate));

        $response->assertOk();
        $response->assertDownload('certificate-'.$certificate->id.'.pdf');
    }

    public function test_other_student_gets_403(): void
    {
        [, $certificate] = $this->certificateWithFile();
        $other = User::factory()->student()->inProgress()->create();

        $this->actingAs($other)->get(route('certificates.download', $certificate))->assertForbidden();
    }

    public function test_assigned_coach_can_download(): void
    {
        [, $certificate] = $this->certificateWithFile();
        $coach = $this->coachAssignedTo($certificate->certification);

        $response = $this->actingAs($coach)->get(route('certificates.download', $certificate));

        $response->assertOk();
        $response->assertDownload('certificate-'.$certificate->id.'.pdf');
    }

    public function test_coach_of_other_certification_gets_403(): void
    {
        [, $certificate] = $this->certificateWithFile();
        $coach = $this->coachAssignedTo(Certification::factory()->published()->create());

        $this->actingAs($coach)->get(route('certificates.download', $certificate))->assertForbidden();
    }

    public function test_admin_can_download_any_certificate(): void
    {
        [, $certificate] = $this->certificateWithFile();
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)->get(route('certificates.download', $certificate));

        $response->assertOk();
        $response->assertDownload('certificate-'.$certificate->id.'.pdf');
    }

    public function test_returns_404_when_pdf_file_is_missing(): void
    {
        [$student, $certificate] = $this->certificateWithFile();
        Storage::disk('private')->delete($certificate->pdf_path);

        $this->actingAs($student)->get(route('certificates.download', $certificate))->assertNotFound();
    }

    public function test_returns_403_before_checking_the_file_for_other_student(): void
    {
        [, $certificate] = $this->certificateWithFile();
        Storage::disk('private')->delete($certificate->pdf_path);
        $other = User::factory()->student()->inProgress()->create();

        $this->actingAs($other)->get(route('certificates.download', $certificate))->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        [, $certificate] = $this->certificateWithFile();

        $this->get(route('certificates.download', $certificate))->assertRedirect(route('login'));
    }

    public function test_download_returns_the_saved_pdf_bytes(): void
    {
        [$student, $certificate] = $this->certificateWithFile();

        $response = $this->actingAs($student)->get(route('certificates.download', $certificate));

        $this->assertSame('%PDF-1.4 test', $response->streamedContent());
    }

    /**
     * 修了済みの受講登録と修了証、private ディスク上の PDF を用意する。
     *
     * @return array{0: User, 1: Certificate}
     */
    private function certificateWithFile(?User $student = null): array
    {
        $student ??= User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->passed()->create();
        $certificate = Certificate::factory()->forEnrollment($enrollment)->create();
        Storage::disk('private')->put($certificate->pdf_path, '%PDF-1.4 test');

        return [$student, $certificate];
    }

    private function coachAssignedTo(Certification $certification): User
    {
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        CertificationCoachAssignment::create([
            'id' => (string) Str::ulid(),
            'certification_id' => $certification->id,
            'user_id' => $coach->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);

        return $coach;
    }
}
