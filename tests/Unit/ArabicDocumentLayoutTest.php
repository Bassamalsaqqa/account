<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Sales\PdfRendererService;
use Mpdf\Mpdf;
use Tests\TestCase;

class ArabicDocumentLayoutTest extends TestCase
{
    public function test_arabic_pdf_kerning_does_not_push_text_off_the_page(): void
    {
        $renderer = new class extends PdfRendererService
        {
            protected function createPdf(string $tempDir, int $horizontalMargin, int $verticalMargin): Mpdf
            {
                $pdf = parent::createPdf($tempDir, $horizontalMargin, $verticalMargin);
                $pdf->SetCompression(false);

                return $pdf;
            }

            public function example(): string
            {
                $title = 'فاتورة شراء PUR-2026-0003';

                return $this->renderHtml(
                    '<html lang="ar" dir="rtl"><body><h2>'.$title.'</h2>'
                    .'<p>تاريخ الترحيل: <span dir="ltr">2026-12-30</span></p>'
                    .'<table><tr><td><strong dir="auto">ورق تصوير A4</strong></td>'
                    .'<td>شركة الورّاق</td></tr></table></body></html>',
                    $title,
                );
            }
        };

        // PDF TJ adjustments use thousandths of a text unit. With PHP JIT 1235
        // the affected renderer emitted 19-digit offsets for ordinary letters.
        $pdf = $renderer->example();
        $this->assertStringContainsString(' Tj', $pdf);
        $this->assertDoesNotMatchRegularExpression('/\\)-?[0-9]{6,}\\(/', $pdf);
    }
}
