<?php

declare(strict_types=1);

namespace App\Application\AI\Sales;

use App\Models\Company;
use App\Models\Customer;
use App\Models\MoneyAccount;
use App\Models\Product;
use App\Models\ProductBarcode;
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
            // Only a deliberate choice survives revalidation. Single matches
            // must still be unique when a review is delivered or approved.
            $picked = $input['chosen'][$key] ?? null;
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

                continue;
            }

            $options = [];
            $input['pending'] = $key;
            $input['choices'] = [];
            foreach ($records as $record) {
                $ref = self::token();
                $input['choices'][$ref] = $record->public_id;
                $label = self::named($record, $input['locale'])['label'];
                $suffix = ' · '.substr($record->public_id, -6);
                if ($record instanceof Customer || $record instanceof Product) {
                    $suffix = ' · '.$record->public_id;
                    if ($record instanceof Product && $record->sku !== null && $record->sku !== '') {
                        $suffix .= ' · '.self::label($record->sku, 128);
                    }
                    if (preg_match('/[\x{0085}\x{2028}\x{2029}]/u', $label.$suffix)) {
                        throw new InvalidArgumentException('Record label cannot be displayed safely.');
                    }
                    $available = 200 - mb_strlen($suffix);
                    if (mb_strlen($label) > $available) {
                        $label = mb_substr($label, 0, $available - 1).'…';
                    }
                }
                $options[] = ['choice_ref' => $ref, 'label' => self::label($label.$suffix)];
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
            ->limit(9)->lockForUpdate()->get()->filter(fn ($record) => self::exact($record, $input['customer']))];
        yield 'warehouse' => ['warehouse', Warehouse::where('company_id', $id)->where('active', true)
            ->where('is_transit', false)->limit(9)->lockForUpdate()->get()];
        yield 'cash_account' => ['cash_account', MoneyAccount::where('company_id', $id)->where('is_active', true)
            ->where('account_type', 'cash')->where('currency_code', 'ILS')->limit(9)->lockForUpdate()->get()];

        $candidates = [];
        foreach ($input['lines'] as $index => $line) {
            // A label can itself begin with a unit. Keep each interpretation paired
            // with its own unit evidence, including the unit encoded by a barcode.
            $readings = $this->readings($line);
            // A different deliberate product choice can change the available units.
            $key = json_encode([$readings, $input['chosen']['product'.$index] ?? null], JSON_THROW_ON_ERROR);
            if (isset($candidates[$key])) {
                yield 'product'.$index => ['product', $candidates[$key][0]];
                yield 'unit'.$index => ['unit', $candidates[$key][1]];

                continue;
            }
            $names = array_map('strval', array_keys($readings));
            $barcodes = ProductBarcode::where('company_id', $id)->whereIn('barcode', $names)
                ->limit(9)->lockForUpdate()->get()->filter(fn ($code) => isset($readings[$code->barcode]));
            $products = Product::where('company_id', $id)->where('active', true)
                ->where(fn ($q) => $q->whereIn('sku', $names)->orWhereIn('name_en', $names)
                    ->orWhereIn('name_ar', $names)->orWhereIn('id', $barcodes->pluck('product_id')))
                ->limit(9)->lockForUpdate()->get();
            if ($products->count() > 8) {
                throw new InvalidArgumentException('Narrow the product selection.');
            }
            $matches = [];
            foreach ($products as $product) {
                foreach ($readings as $name => $aliases) {
                    $barcode = $barcodes->where('product_id', $product->id)->firstWhere('barcode', '===', (string) $name);
                    $direct = self::exact($product, [(string) $name]) || strtolower((string) $product->sku) === strtolower((string) $name);
                    if (! $direct && ! $barcode) {
                        continue;
                    }
                    if (isset($matches[$product->id]) || ($direct && $barcode?->unit_id !== null)) {
                        throw new InvalidArgumentException('Specify an unambiguous product and unit.');
                    }
                    $matches[$product->id] = [$aliases, $barcode?->unit_id];
                }
            }
            $products = $products->filter(fn ($product) => isset($matches[$product->id]));
            yield 'product'.$index => ['product', $products];
            $product = isset($input['chosen']['product'.$index])
                ? $products->firstWhere('public_id', $input['chosen']['product'.$index]) : $products->first();
            [$aliases, $barcodeUnit] = $matches[$product->id];
            $units = ProductUnit::where('company_id', $id)->where('product_id', $product->id)->where('active', true)
                ->when($barcodeUnit, fn ($q) => $q->where('unit_id', $barcodeUnit))
                ->when(! $aliases && ! $barcodeUnit, fn ($q) => $q->where('is_default_sale', true))->lockForUpdate()->pluck('unit_id');
            $available = Unit::where('company_id', $id)->whereIn('id', $units)->where('active', true)
                ->when($aliases, fn ($q) => $q->where(fn ($q) => $q->whereIn('name_en', $aliases)
                    ->orWhereIn('name_ar', $aliases)->orWhereIn('code', $aliases)))
                ->limit(9)->lockForUpdate()->get()->filter(fn ($unit) => ! $aliases || self::exact($unit, $aliases)
                    || in_array(strtolower($unit->code), $aliases, true));
            $candidates[$key] = [$products, $available];
            yield 'unit'.$index => ['unit', $available];
        }
    }

    /** @param list<string> $names */
    private static function exact(Model $record, array $names): bool
    {
        $names = array_map('strtolower', $names);

        return in_array(strtolower((string) $record->getAttribute('name_en')), $names, true)
            || in_array(strtolower((string) $record->getAttribute('name_ar')), $names, true);
    }

    /** @param array<string,mixed> $line
     * @return array<int|string,list<string>>
     */
    private function readings(array $line): array
    {
        $result = [];
        foreach ($line['names'] as $name) {
            $result[$name] = $line['unit'];
            if ($line['unit']) {
                continue;
            }
            // Retain the established plural forms where the catalogue uses singular nouns.
            if (in_array($name, ['دفاتر جامعية', 'دفاتر ملاحظات'], true)) {
                $result[$name === 'دفاتر جامعية' ? 'دفتر جامعي' : 'دفتر ملاحظات'] = [];
            }
            $words = explode(' ', $name);
            $prefix = [];
            while (count($words) > 1 && count($prefix) < 3) {
                $prefix[] = array_shift($words);
                $result[implode(' ', $words)] = PartialSaleText::units(strtolower(implode(' ', $prefix)));
            }
        }

        return $result;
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
