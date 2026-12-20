<?php

declare(strict_types=1);

namespace Tests\Unit\Mobile\Contract;

use App\Support\Mobile\WireResponse;
use Tests\TestCase;

final class WireResponseTest extends TestCase
{
    public function test_maximum_database_decimals_remain_strings_and_wire_overflow_is_rejected(): void
    {
        $fixture = json_decode(file_get_contents(base_path('docs/integration/mobile-v1/fixtures/golden-product-catalog.json')));
        foreach (['99999999999999.999999', '90071992547409.123456'] as $value) {
            $fixture->products[0]->unit_price = $value;
            $fixture->products[0]->available_quantity = $value;
            $this->assertTrue(WireResponse::accepts($fixture, 'product-catalog-response'));
            $decoded = json_decode(json_encode($fixture, JSON_THROW_ON_ERROR));
            $this->assertSame($value, $decoded->products[0]->unit_price);
            $this->assertSame($value, $decoded->products[0]->available_quantity);
        }
        $fixture->products[0]->unit_price = '100000000000000.000000';
        $this->assertFalse(WireResponse::accepts($fixture, 'product-catalog-response'));
    }

    public function test_percentage_and_unicode_wire_bounds_are_enforced_without_rounding(): void
    {
        $fixture = json_decode(file_get_contents(base_path('docs/integration/mobile-v1/fixtures/golden-product-catalog.json')));
        foreach (['0.000000', '16.123456', '100.000000'] as $percentage) {
            $fixture->products[0]->tax_rate_id = '01JCV8X9MDPTRSVWXYZ0123456';
            $fixture->products[0]->tax_rate = $percentage;
            $this->assertTrue(WireResponse::accepts($fixture, 'product-catalog-response'));
        }
        $fixture->products[0]->tax_rate = '100.000001';
        $this->assertFalse(WireResponse::accepts($fixture, 'product-catalog-response'));
        $fixture->products[0]->tax_rate = null;
        $fixture->products[0]->tax_rate_id = null;
        $fixture->products[0]->name = str_repeat('ع', 255);
        $this->assertTrue(WireResponse::accepts($fixture, 'product-catalog-response'));
        $fixture->products[0]->name = str_repeat('ع', 256);
        $this->assertFalse(WireResponse::accepts($fixture, 'product-catalog-response'));
        $this->assertSame(256, mb_strlen($fixture->products[0]->name));
    }

    public function test_format_validation_and_numeric_bounds_enforced(): void
    {
        $loginFixture = json_decode(file_get_contents(base_path('docs/integration/mobile-v1/fixtures/golden-auth-login.json')))->response;
        $this->assertTrue(WireResponse::accepts($loginFixture, 'auth-login-response'));

        // Invalid date-time format fails validation
        $loginFixture->expires_at = 'not-a-date-time';
        $this->assertFalse(WireResponse::accepts($loginFixture, 'auth-login-response'));

        // Valid date-time format succeeds
        $loginFixture->expires_at = '2026-11-17T12:00:00Z';
        $this->assertTrue(WireResponse::accepts($loginFixture, 'auth-login-response'));

        // Invalid email format in actor profile fails
        $loginFixture->actor->email = 'not-an-email';
        $this->assertFalse(WireResponse::accepts($loginFixture, 'auth-login-response'));

        $loginFixture->actor->email = 'cashier@example.com';
        $this->assertTrue(WireResponse::accepts($loginFixture, 'auth-login-response'));
    }

    public function test_bootstrap_offline_policy_conditional_structure(): void
    {
        $bootstrapFixture = json_decode(file_get_contents(base_path('docs/integration/mobile-v1/fixtures/golden-bootstrap.json')));
        $this->assertTrue(WireResponse::accepts($bootstrapFixture, 'bootstrap-response'));

        // When disabled: must NOT have max_offline_* properties per rev2 schema conditional
        $this->assertFalse($bootstrapFixture->offline_policy->enabled);
        $this->assertFalse(isset($bootstrapFixture->offline_policy->max_offline_hours));

        // Adding max_offline_hours when enabled is false violates the conditional contract
        $invalidDisabled = clone $bootstrapFixture;
        $invalidDisabled->offline_policy = (object) [
            'enabled' => false,
            'availability' => 'unavailable',
            'max_offline_hours' => 12,
        ];
        $this->assertFalse(WireResponse::accepts($invalidDisabled, 'bootstrap-response'));
    }

    public function test_product_catalog_accepts_null_unit_price_and_rejects_invalid_price(): void
    {
        $fixture = json_decode(file_get_contents(base_path('docs/integration/mobile-v1/fixtures/golden-product-catalog.json')));
        $this->assertTrue(WireResponse::accepts($fixture, 'product-catalog-response'));

        // Null unit_price is accepted for unpriced products
        $fixture->products[0]->unit_price = null;
        $fixture->products[0]->default_unit->sale_price = null;
        $fixture->products[0]->units[0]->sale_price = null;
        $this->assertTrue(WireResponse::accepts($fixture, 'product-catalog-response'));

        // Invalid negative unit_price is rejected
        $fixture->products[0]->unit_price = '-1.000000';
        $this->assertFalse(WireResponse::accepts($fixture, 'product-catalog-response'));
    }

    public function test_customer_directory_accepts_null_code_and_rejects_empty_code(): void
    {
        $fixture = json_decode(file_get_contents(base_path('docs/integration/mobile-v1/fixtures/golden-customer-directory.json')));
        $this->assertTrue(WireResponse::accepts($fixture, 'customer-directory-response'));

        // Null customer code is accepted
        $fixture->customers[0]->code = null;
        $this->assertTrue(WireResponse::accepts($fixture, 'customer-directory-response'));

        // Empty string customer code is rejected (minLength: 1)
        $fixture->customers[0]->code = '';
        $this->assertFalse(WireResponse::accepts($fixture, 'customer-directory-response'));
    }

    public function test_lookup_products_must_be_a_distinct_subset_of_requested_ids(): void
    {
        $lookup = json_decode((string) file_get_contents(base_path('docs/integration/mobile-v1/fixtures/golden-product-lookup.json')), flags: JSON_THROW_ON_ERROR);

        // Missing products may be omitted and the result order can differ from the request.
        $lookup->lookup_context->requested_ids = array_reverse($lookup->lookup_context->requested_ids);
        $this->assertTrue(WireResponse::accepts($lookup, 'product-catalog-response'));

        // Two different rows with the same requested ID.
        $lookup->products[1]->id = $lookup->products[0]->id;
        $this->assertFalse(WireResponse::accepts($lookup, 'product-catalog-response'));

        // A distinct, well-formed ULID outside the requested set.
        $lookup->products[1]->id = '01JCV8X9M9ABCDEFGHJKMNPQRS';
        $this->assertFalse(WireResponse::accepts($lookup, 'product-catalog-response'));
    }

    public function test_product_catalog_oneof_accepts_lookup_and_rejects_hybrid_or_malformed_envelopes(): void
    {
        $legacy = json_decode((string) file_get_contents(base_path('docs/integration/mobile-v1/fixtures/golden-product-catalog.json')));
        $lookup = json_decode((string) file_get_contents(base_path('docs/integration/mobile-v1/fixtures/golden-product-lookup.json')));

        $this->assertTrue(WireResponse::accepts($legacy, 'product-catalog-response'));
        $this->assertTrue(WireResponse::accepts($lookup, 'product-catalog-response'));

        // Empty products array in lookup mode (all requested IDs omitted) is valid
        $emptyLookup = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
        $emptyLookup->products = [];
        $this->assertTrue(WireResponse::accepts($emptyLookup, 'product-catalog-response'));

        // Hybrid legacy + lookup_context must be rejected
        $hybridLegacy = json_decode((string) json_encode($legacy, JSON_THROW_ON_ERROR));
        $hybridLegacy->lookup_context = json_decode((string) json_encode($lookup->lookup_context, JSON_THROW_ON_ERROR));
        $this->assertFalse(WireResponse::accepts($hybridLegacy, 'product-catalog-response'));

        // Hybrid lookup + catalog_snapshot_version / next_cursor / has_more must be rejected
        foreach ([
            'catalog_snapshot_version' => 'snap-1',
            'next_cursor' => null,
            'has_more' => false,
        ] as $forbiddenKey => $forbiddenValue) {
            $hybridLookup = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
            $hybridLookup->{$forbiddenKey} = $forbiddenValue;
            $this->assertFalse(WireResponse::accepts($hybridLookup, 'product-catalog-response'));
        }

        // Lookup without lookup_context (and without legacy fields) must be rejected
        $missingContext = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
        unset($missingContext->lookup_context);
        $this->assertFalse(WireResponse::accepts($missingContext, 'product-catalog-response'));

        // Lookup discriminator & bounds validation
        $wrongMode = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
        $wrongMode->lookup_context->mode = 'ids';
        $this->assertFalse(WireResponse::accepts($wrongMode, 'product-catalog-response'));

        $intVersion = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
        $intVersion->lookup_context->schema_version = 1;
        $this->assertFalse(WireResponse::accepts($intVersion, 'product-catalog-response'));

        $wrongVersion = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
        $wrongVersion->lookup_context->schema_version = '2';
        $this->assertFalse(WireResponse::accepts($wrongVersion, 'product-catalog-response'));

        $nullWarehouse = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
        $nullWarehouse->lookup_context->warehouse_id = null;
        $this->assertFalse(WireResponse::accepts($nullWarehouse, 'product-catalog-response'));

        $emptyRequestedIds = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
        $emptyRequestedIds->lookup_context->requested_ids = [];
        $this->assertFalse(WireResponse::accepts($emptyRequestedIds, 'product-catalog-response'));

        $duplicateRequestedIds = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
        $duplicateRequestedIds->lookup_context->requested_ids = [
            $lookup->lookup_context->requested_ids[0],
            $lookup->lookup_context->requested_ids[0],
        ];
        $this->assertFalse(WireResponse::accepts($duplicateRequestedIds, 'product-catalog-response'));

        $thirtyOneIds = [];
        for ($i = 0; $i < 31; $i++) {
            $thirtyOneIds[] = sprintf('01JCV8X9M6A1B2C3D4E5F6%02d00', $i);
        }
        $overMaxRequestedIds = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
        $overMaxRequestedIds->lookup_context->requested_ids = $thirtyOneIds;
        $this->assertFalse(WireResponse::accepts($overMaxRequestedIds, 'product-catalog-response'));

        $extraContextProp = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
        $extraContextProp->lookup_context->extra = 'unexpected';
        $this->assertFalse(WireResponse::accepts($extraContextProp, 'product-catalog-response'));

        $extraRootProp = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
        $extraRootProp->extra = 'unexpected';
        $this->assertFalse(WireResponse::accepts($extraRootProp, 'product-catalog-response'));

        // Root common product item validation still applies in lookup mode
        $badItemPrice = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
        $badItemPrice->products[0]->unit_price = '-5.000000';
        $this->assertFalse(WireResponse::accepts($badItemPrice, 'product-catalog-response'));

        $badItemTax = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
        $badItemTax->products[0]->tax_rate = '16.000000';
        $this->assertFalse(WireResponse::accepts($badItemTax, 'product-catalog-response'));

        $overMaxProducts = json_decode((string) json_encode($lookup, JSON_THROW_ON_ERROR));
        $overMaxProducts->products = array_fill(0, 31, $lookup->products[0]);
        $this->assertFalse(WireResponse::accepts($overMaxProducts, 'product-catalog-response'));
    }
}
