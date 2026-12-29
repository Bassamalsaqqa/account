<?php

declare(strict_types=1);

namespace App\Application\AI\Sales;

use App\Models\Company;
use App\Models\Customer;
use App\Models\MoneyAccount;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class SaleCandidates
{
    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function resolve(Company $company, array $input): array
    {
        $resolved = [];
        foreach ($this->matches($company, $input) as $key => [$field, $records]) {
            $picked = $input['selected'][$key] ?? null;
            if ($picked !== null) {
                if (! ($resolved[$key] = $records->firstWhere('public_id', $picked))) {
                    throw new StaleQuote;
                }

                continue;
            }
            if ($records->isEmpty() || $records->count() > 8) {
                throw new InvalidArgumentException('Specify a matching company record.');
            }
            if ($records->count() === 1 && ($input['pending'] ?? null) !== $key) {
                $resolved[$key] = $records->first();
                $input['selected'][$key] = $resolved[$key]->public_id;

                continue;
            }

            $options = [];
            $input['pending'] = $key;
            $input['choices'] = [];
            foreach ($records as $record) {
                $ref = self::token();
                $input['choices'][$ref] = $record->public_id;
                $label = self::named($record, $input['locale'])['label'];
                $suffix = $record instanceof Product && $record->sku ? $record->sku : substr($record->public_id, -6);
                $options[] = ['choice_ref' => $ref, 'label' => self::label($label.' · '.$suffix)];
            }

            return ['choice' => ['field' => $field, 'options' => $options], 'private' => ['input' => $input]];
        }

        return ['input' => $input, 'resolved' => $resolved];
    }

    /** @param array<string,mixed> $input
     * @return \Generator<string,array<mixed>>
     */
    private function matches(Company $company, array $input): \Generator
    {
        $id = $company->id;
        yield 'customer' => ['customer', Customer::where('company_id', $id)->where('status', 'active')
            ->where(fn ($q) => $q->whereIn('name_en', $input['customer'])->orWhereIn('name_ar', $input['customer']))
            ->limit(9)->lockForUpdate()->get()];
        yield 'warehouse' => ['warehouse', Warehouse::where('company_id', $id)->where('active', true)
            ->where('is_transit', false)->limit(9)->lockForUpdate()->get()];
        yield 'cash_account' => ['cash_account', MoneyAccount::where('company_id', $id)->where('is_active', true)
            ->where('account_type', 'cash')->where('currency_code', 'ILS')->limit(9)->lockForUpdate()->get()];

        foreach ($input['lines'] as $index => $line) {
            $products = Product::where('company_id', $id)->where('active', true)
                ->whereIn($input['locale'] === 'en' ? 'sku' : 'name_ar', $line['names'])->limit(9)->lockForUpdate()->get();
            yield 'product'.$index => ['product', $products];
            $product = isset($input['selected']['product'.$index])
                ? $products->firstWhere('public_id', $input['selected']['product'.$index]) : $products->first();
            $units = ProductUnit::where('company_id', $id)->where('product_id', $product->id)->where('active', true)
                ->when(! $line['unit'], fn ($q) => $q->where('is_default_sale', true))->lockForUpdate()->pluck('unit_id');
            yield 'unit'.$index => ['unit', Unit::where('company_id', $id)->whereIn('id', $units)->where('active', true)
                ->when($line['unit'], fn ($q) => $q->where(fn ($q) => $q->whereIn('name_en', $line['unit'])->orWhereIn('name_ar', $line['unit'])))
                ->limit(9)->lockForUpdate()->get()];
        }
    }

    public static function token(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** @return array{id:string,label:string} */
    public static function named(Model $model, string $locale): array
    {
        return ['id' => $model->getAttribute('public_id'), 'label' => self::label($model->getAttribute('name_'.$locale) ?: ($model->getAttribute('name_ar') ?: $model->getAttribute('name_en')))];
    }

    public static function label(?string $value, int $limit = 200): string
    {
        if ($value === null || mb_strlen($value) > $limit || ! preg_match('/^(?=.*\S)[^\x00-\x1f\x7f\x{202a}-\x{202e}\x{2066}-\x{2069}]+$/uD', $value)) {
            throw new InvalidArgumentException('Record label cannot be displayed safely.');
        }

        return $value;
    }
}
