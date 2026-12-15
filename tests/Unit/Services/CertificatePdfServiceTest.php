<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Certificate;
use App\Services\CertificatePdfService;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class CertificatePdfServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_saves_pdf_to_private_disk_at_pdf_path(): void
    {
        Storage::fake('private');
        $certificate = Certificate::factory()->create();

        (new CertificatePdfService)->generate($certificate);

        Storage::disk('private')->assertExists($certificate->pdf_path);
        $this->assertStringStartsWith('%PDF-', Storage::disk('private')->get($certificate->pdf_path));
    }

    public function test_does_not_save_to_public_disk(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        $certificate = Certificate::factory()->create();

        (new CertificatePdfService)->generate($certificate);

        Storage::disk('public')->assertMissing($certificate->pdf_path);
    }

    public function test_embeds_japanese_font(): void
    {
        Storage::fake('private');
        $certificate = Certificate::factory()->create();

        (new CertificatePdfService)->generate($certificate);

        // 日本語が □ にならないよう、mPDF 同梱の日本語用フォントが埋め込まれている
        $this->assertStringContainsString('Sun-ExtA', Storage::disk('private')->get($certificate->pdf_path));
    }

    public function test_throws_when_saving_fails(): void
    {
        $certificate = Certificate::factory()->create();
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')->once()->andReturn(false);
        Storage::shouldReceive('disk')->with('private')->andReturn($disk);

        $this->expectException(\RuntimeException::class);

        (new CertificatePdfService)->generate($certificate);
    }
}
