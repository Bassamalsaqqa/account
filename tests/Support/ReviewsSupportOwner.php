<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Company;
use Dom\HTMLDocument;

trait ReviewsSupportOwner
{
    private function reviewSupportOwner(Company $company): string
    {
        $response = $this->get(route('platform.companies.show', $company->public_id))->assertOk();
        $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR, 'UTF-8');
        $form = $page->querySelector('form[action="'.route('platform.support.start', $company->public_id).'"]');
        $review = $form?->querySelector('input[type="hidden"][name="owner_review"]')?->getAttribute('value');
        $this->assertNotEmpty($review);

        return $review;
    }
}
