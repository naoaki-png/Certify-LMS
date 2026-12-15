<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Certificate;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * 修了証 PDF を作り、private ディスクの `pdf_path` に保存する Service。
 * 修了証の発行(`Certificate\IssueAction`)と初期データ(Seeder)から呼ぶ。
 *
 * mPDF の既定フォントには日本語が無いため、文字から言語を見分けて(autoScriptToLang)
 * 日本語用フォントへ切り替える(autoLangToFont)設定を付ける。
 * private ディスクは失敗しても例外を投げない設定(throw=false)なので、保存の戻り値を見て例外にする。
 */
final class CertificatePdfService
{
    public function generate(Certificate $certificate): void
    {
        $html = view('certificates.pdf', ['certificate' => $certificate])->render();
        $mpdf = new Mpdf;
        $mpdf->autoScriptToLang = true;
        $mpdf->autoLangToFont = true;
        $mpdf->WriteHTML($html);
        $pdf = $mpdf->Output('', Destination::STRING_RETURN);
        if (! Storage::disk('private')->put($certificate->pdf_path, $pdf)) {
            throw new \RuntimeException('修了証 PDF の保存に失敗しました。');
        }
    }
}
