<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Domain\Sales\Documents\DocumentData;

final class DocumentRenderer
{
    /** @param array<string,string> $publicLinks */
    public function html(DocumentData $data, ?string $qrDataUri = null, bool $printControls = false, array $publicLinks = [], bool $reviewOnly = false): string
    {
        if ($reviewOnly) {
            // The same public allowlist and size limits apply before a link exists.
            app(IssuedDocumentContent::class)->validate($data->toArray());
        } else {
            app(DocumentRenderLimits::class)->assertDocument($data);
        }
        $previousLocale = app()->getLocale();
        try {
            app()->setLocale($data->locale);

            return view('pdf.document', [
                'data' => $data,
                'qrDataUri' => $qrDataUri,
                'printControls' => $printControls || $reviewOnly,
                'publicLinks' => $publicLinks,
                'reviewOnly' => $reviewOnly,
            ])->render();
        } finally {
            app()->setLocale($previousLocale);
        }
    }
}
