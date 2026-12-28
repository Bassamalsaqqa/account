<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Livewire\Pages\Customers\CustomerIndex;
use App\Livewire\Pages\Purchasing\VendorIndex;
use App\Models\Customer;
use App\Models\Vendor;
use App\Services\Search\ArabicSearchNormalizer;
use App\Services\Search\GlobalSearch;
use App\Services\Search\SearchableSelectorService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase8\TradeTestCase;

final class PartyPhoneSearchTest extends TradeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->activateUser($this->owner);
    }

    /** @return list<array{'customer'|'vendor'}> */
    public static function sides(): array
    {
        return [['customer'], ['vendor']];
    }

    private function party(string $side, string $name, string $phone, string $code): Customer|Vendor
    {
        $class = $side === 'customer' ? Customer::class : Vendor::class;

        return $class::create([
            'company_id' => $this->company->id,
            'name_ar' => $name, 'name_en' => $name, 'code' => $code,
            'phone' => $phone, 'status' => 'active', 'created_by' => $this->owner->id,
        ]);
    }

    #[DataProvider('sides')]
    public function test_explicit_international_prefix_is_not_a_substring(string $side): void
    {
        $local = $this->party($side, 'Local', '0599-703 015', 'LOCAL');
        $foreign = $this->party($side, 'International', '+۹۷۰ ۵۹-۲۲۲ ۴۶۱۰', 'INTL');
        $search = '+٩٧٠';
        $matches = app(GlobalSearch::class)->search($search);
        $this->assertSame([$foreign->public_id], array_column($matches[$side] ?? [], 'public_id'));
        $items = app(SearchableSelectorService::class)->search($this->company, $this->owner, $side, $search);
        $this->assertSame([(string) $foreign->id], array_column($items['items'], 'id'));

        Livewire::test($side === 'customer' ? CustomerIndex::class : VendorIndex::class)
            ->set('search', $search)
            ->assertSee(route($side.'s.show', $foreign->public_id))
            ->assertDontSee(route($side.'s.show', $local->public_id));
        $this->assertContains($local->public_id, array_column(app(GlobalSearch::class)->search('970')[$side], 'public_id'));
    }

    #[DataProvider('sides')]
    public function test_code_and_phone_are_found_before_partial_matches_at_the_result_limit(string $side): void
    {
        foreach (range(1, 7) as $digit) {
            $this->party($side, 'Early '.$digit, '05'.$digit.'-412 3087', 'EARLY'.$digit);
        }
        $owner = $this->party($side, 'Zebra', '0599333310', '4123087');
        $phone = $this->party($side, 'Zinc', '٤١٢ ۳۰۸۷', 'ZINC');
        $term = '4123087';
        $matches = app(GlobalSearch::class)->search($term);
        $this->assertSame([$owner->public_id, $phone->public_id], array_slice(array_column($matches[$side] ?? [], 'public_id'), 0, 2));
        $items = app(SearchableSelectorService::class)->search($this->company, $this->owner, $side, $term, limit: 2);
        $this->assertSame([(string) $owner->id, (string) $phone->id], array_column($items['items'], 'id'));
        Livewire::test($side === 'customer' ? CustomerIndex::class : VendorIndex::class)
            ->set('search', $term)
            ->assertSeeInOrder(['Zebra', 'Zinc', 'Early 1']);
    }

    public function test_phone_only_input_does_not_fold_name_columns_or_match_only_marks(): void
    {
        foreach (['059 123', '٠٥٩-۱۲۳', '۰۵۹ ۱۲۳', 'ـَ'] as $term) {
            $query = Customer::query();
            ArabicSearchNormalizer::applySearchTerms($query, $term, ['name_ar', 'code', 'phone'], ['name_ar']);
            $this->assertStringNotContainsString('REGEXP_REPLACE', $query->toSql());
            $this->assertNotContains('%%', $query->getBindings());
            $this->assertFalse(ArabicSearchNormalizer::shouldApplyFolding($term));
        }
        $this->assertTrue(ArabicSearchNormalizer::shouldApplyFolding('محل ١٢٣'));
    }
}
