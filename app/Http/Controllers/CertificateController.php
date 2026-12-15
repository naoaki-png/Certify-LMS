<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Certificate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 修了証 PDF のダウンロード。
 *
 * 認可は CertificatePolicy::download(本人 / 担当コーチ / admin、権限なしは 403)。
 * PDF が private ディスクに無ければ 404。ファイル名は certificate-{ID}.pdf の添付ファイルで返す。
 */
class CertificateController extends Controller
{
    public function download(Certificate $certificate): StreamedResponse
    {
        $this->authorize('download', $certificate);

        $disk = Storage::disk('private');
        abort_unless($disk->exists($certificate->pdf_path), 404);

        return $disk->download($certificate->pdf_path, 'certificate-'.$certificate->id.'.pdf');
    }
}
