<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\AI\Media\AudioTranscript;
use App\Application\AI\Media\Extraction;
use App\Application\AI\Media\InvoiceDocument;
use App\Application\AI\Media\MediaUnavailable;
use PHPUnit\Framework\TestCase;

final class AssistantReviewedMediaExtractionTest extends TestCase
{
    public function test_invoice_matching_tolerates_ocr_spacing_and_local_digits_without_losing_leading_zeros_or_scope(): void
    {
        $document = new InvoiceDocument('Paper Store', 'P-0042');
        $fingerprint = $document->fingerprint('shop');
        self::assertSame($fingerprint, (new InvoiceDocument(' PAPER   store ', 'P-۰٠٤٢'))->fingerprint('shop'));
        self::assertNotSame($fingerprint, (new InvoiceDocument('Paper Store', 'P-42'))->fingerprint('shop'));
        self::assertNotSame($fingerprint, (new InvoiceDocument('Another Store', 'P-0042'))->fingerprint('shop'));
        self::assertNotSame($fingerprint, $document->fingerprint('other-shop'));
    }

    public function test_only_editable_audio_preserves_uncertainty(): void
    {
        $audio = '{"transcript":"قبضت خمس…","uncertain":true}';
        $invoice = '{"document":"supplier_invoice","page":1,"supplier":"Store","number":"42","transcript":"Store 42","uncertain":true}';
        foreach ([
            ['audio', $audio, false], ['text', $audio, true], ['vision', $invoice, true],
            ['audio', '{"transcript":"ok","uncertain":1}', true],
            ['audio', '{"transcript":"ok","uncertain":true,"action":"approve"}', true],
        ] as [$purpose, $json, $editable]) {
            try {
                Extraction::parse($purpose, $json, $editable);
                self::fail('Unexpected instruction or malformed evidence.');
            } catch (MediaUnavailable) {
                self::addToAssertionCount(1);
            }
        }

        $result = Extraction::parse('audio', $audio, true);
        self::assertInstanceOf(AudioTranscript::class, $result);
        self::assertTrue($result->uncertain);
        self::assertSame('قبضت خمس…', $result->text);
    }
}
