<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Inventory\Concerns;

use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Livewire\Pages\Inventory\StockFormFeedback;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Services\Search\ProductCodeMatch;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Throwable;

trait HandlesInventoryDraftControls
{
    /** @var array{product_id: int, base_unit_id: int, conversions: array<int, string>}|null */
    #[Locked]
    public ?array $unitReview = null;

    /**
     * Authorize active company context, membership, and inventory permissions.
     */
    abstract protected function authorizeInventoryContext(): Company;

    abstract protected function resetProductFields(?Product $product): void;

    /**
     * Handle camera barcode scan for selecting product and unit on draft inventory forms.
     * ONLY selects draft product/unit; warehouse and lot remain authority; never posts.
     *
     * @return array{ok: bool, message: string}
     */
    public function scanCameraBarcode(mixed $code): array
    {
        // 1. Fresh actor, company context, locked company guard and permissions
        $company = $this->authorizeInventoryContext();

        // 2. Exact bounded string validation (1..128 chars, non-empty, no control chars or URL commands)
        if (! is_string($code)) {
            return [
                'ok' => false,
                'message' => __('refinement.invalid_barcode_format'),
            ];
        }

        $raw = trim($code);
        if ($raw === '' || mb_strlen($raw) > 128) {
            return [
                'ok' => false,
                'message' => mb_strlen($raw) > 128
                    ? __('refinement.barcode_too_long')
                    : __('refinement.invalid_barcode_format'),
            ];
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $raw) || preg_match('/^(?:javascript|data|file|vbscript):/i', $raw)) {
            return [
                'ok' => false,
                'message' => __('refinement.invalid_barcode_format'),
            ];
        }

        $match = ProductCodeMatch::scan((int) $company->id, $raw, stockOnly: true);
        $product = $match->product;
        if ($product === null) {
            return ['ok' => false, 'message' => __($match->invalidUnit ? 'refinement.invalid_unit' : 'refinement.barcode_not_found')];
        }

        $unit = $match->unit ?? ProductCodeMatch::units($product)->where('is_base', true)->first();
        if ($unit === null) {
            return ['ok' => false, 'message' => __('refinement.invalid_unit')];
        }
        $this->applyProductSelection($product, (int) $unit->unit_id);

        return [
            'ok' => true,
            'message' => __('refinement.product_selected'),
        ];
    }

    /**
     * Shared authorized product and barcode unit selection for inventory draft forms.
     * Revalidates product, company, and package unit on the server.
     */
    public function selectProduct(mixed $productId, mixed $productUnitId = null): bool
    {
        $company = $this->authorizeInventoryContext();

        if ($productId === null || $productId === '' || $productId === 0) {
            $this->applyProductSelection(null, null);

            return true;
        }

        $product = $this->draftProduct($company, (int) $productId);
        if ($product === null) {
            return false;
        }

        if ($productUnitId === null || $productUnitId === '') {
            // Ordinary selection targets the declared base, even on a legacy product
            // missing its base mapping. Posting still requires a healthy mapping.
            $unitId = ProductCodeMatch::units($product)->where('is_base', true)->value('unit_id');
            if ($unitId === null && ! $product->productUnits()->where('unit_id', $product->base_unit_id)->exists()) {
                $unitId = $product->baseUnit()->where('company_id', $company->id)->where('active', true)->value('id');
            }
        } else {
            $unitId = ProductCodeMatch::units($product)->whereKey((int) $productUnitId)->value('unit_id');
        }
        if ($unitId === null) {
            return false;
        }

        $this->applyProductSelection($product, (int) $unitId);

        return true;
    }

    public function updatedProductId(): void
    {
        $company = $this->authorizeInventoryContext();
        if ($this->product_id !== null && $this->product_id === ($this->unitReview['product_id'] ?? null)) {
            return;
        }

        $product = $this->product_id ? $this->draftProduct($company, $this->product_id) : null;
        $this->applyProductSelection($product, $product?->base_unit_id);
    }

    private function draftProduct(Company $company, int $productId): ?Product
    {
        return Product::where('company_id', $company->id)
            ->where('active', true)
            ->where('track_stock', true)
            ->where('product_type', Product::TYPE_STOCK)
            ->find($productId);
    }

    private function applyProductSelection(?Product $product, ?int $unitId): void
    {
        if ($product === null || $this->unitReview === null
            || $this->unitReview['product_id'] !== (int) $product->id
            || $this->unitReview['base_unit_id'] !== (int) $product->base_unit_id) {
            $this->resetProductFields($product);
            $this->resetErrorBag(['product_id', 'unit_cost_base', 'lot_id', 'lot_number', 'expiry_date']);
        }

        $this->product_id = $product?->id;
        $this->unit_id = $unitId;
        $this->unitReview = null;
        if ($this->getErrorBag()->has('unit_id')) {
            $this->resetErrorBag('unit_id');
            $this->errorMessage = null;
        }
    }

    /** @return Collection<int, Unit> */
    private function inventoryUnitOptions(?Product $product): Collection
    {
        if ($product === null) {
            return collect();
        }

        $units = [];
        if ($product->baseUnit !== null) {
            $units[$product->base_unit_id] = $product->baseUnit;
        }
        $conversions = [];
        foreach ($product->productUnits as $mapping) {
            if ($mapping->unit !== null && $mapping->active && $mapping->unit->active) {
                $units[$mapping->unit_id] = $mapping->unit;
                $conversions[$mapping->unit_id] = (string) $mapping->conversion_to_base;
            }
        }

        // The deferred select may first reach the server with save. Pin all options
        // shown on selection. Unrelated renders can invalidate, never renew, review.
        if ($this->unitReview === null) {
            $this->unitReview = [
                'product_id' => (int) $product->id,
                'base_unit_id' => (int) $product->base_unit_id,
                'conversions' => $conversions,
            ];
        } else {
            $this->unitReview['conversions'] = $this->unitReview['base_unit_id'] === (int) $product->base_unit_id
                ? array_intersect_assoc($this->unitReview['conversions'], $conversions)
                : [];
        }

        return collect(array_values($units));
    }

    /** @return array{base_unit_id: int, conversion_to_base: string} */
    private function reviewedUnit(): array
    {
        $review = $this->unitReview;
        $unitId = $this->unit_id;
        if ($review === null || $review['product_id'] !== $this->product_id
            || $unitId === null || ! isset($review['conversions'][$unitId])) {
            throw new InvalidUnitConversionException('Select the product again to review the unit.');
        }

        return ['base_unit_id' => $review['base_unit_id'], 'conversion_to_base' => $review['conversions'][$unitId]];
    }

    private function reportEntryFailure(Throwable $error): void
    {
        [$field, $this->errorMessage] = $error instanceof InvalidUnitConversionException
            ? ['unit_id', __('stock_workflow.review_unit')]
            : StockFormFeedback::failure($error);
        if ($field !== null) {
            $this->addError($field, $this->errorMessage);
        }
    }

    /**
     * Exact server quantity stepper for inventory draft forms.
     */
    public function stepInventoryQuantity(string $direction): void
    {
        // 1. Fresh authorization
        $company = $this->authorizeInventoryContext();

        // 2. Validate direction
        $validDirections = ['up', '+', 'increment', 'down', '-', 'decrement'];
        $dir = strtolower(trim($direction));
        if (! in_array($dir, $validDirections, true)) {
            $this->addError('quantity', __('refinement.invalid_direction'));

            return;
        }

        // 3. Resolve active selected same-company product
        if (empty($this->product_id)) {
            $this->addError('quantity', __('refinement.select_product_first'));

            return;
        }

        $product = $this->draftProduct($company, $this->product_id);

        if ($product === null) {
            $this->addError('quantity', __('refinement.barcode_not_found'));

            return;
        }

        // 4. Resolve active selected same-company unit
        $unitId = $this->unit_id ?? $product->base_unit_id;
        if (empty($unitId)) {
            $this->addError('quantity', __('refinement.invalid_unit'));

            return;
        }

        /** @var Unit|null $unit */
        $unit = Unit::where('company_id', $company->id)
            ->where('active', true)
            ->find($unitId);

        if ($unit === null) {
            $this->addError('quantity', __('refinement.invalid_unit'));

            return;
        }

        $isPermitted = ProductUnit::where('company_id', $company->id)
            ->where('product_id', $product->id)
            ->where('unit_id', $unit->id)
            ->where('active', true)
            ->exists();

        if (! $isPermitted) {
            $this->addError('quantity', __('refinement.invalid_unit'));

            return;
        }

        // 5. Unit precision & step quantum
        $allowsFraction = (bool) $unit->allows_fraction;
        $maxDecimals = $allowsFraction ? min(max(0, (int) $unit->decimal_places), 6) : 0;

        if ($allowsFraction && $maxDecimals > 0) {
            $stepValue = '0.'.str_repeat('0', $maxDecimals - 1).'1';
        } else {
            $stepValue = '1';
        }

        // 6. Current quantity validation (zero allowed in draft input)
        $rawCurrent = trim((string) $this->quantity);
        if ($rawCurrent === '') {
            $rawCurrent = '0';
        }

        if (str_contains($rawCurrent, '.')) {
            $rawCurrent = rtrim(rtrim($rawCurrent, '0'), '.');
        }

        $pattern = ($allowsFraction && $maxDecimals > 0)
            ? '/^\d{1,12}(?:\.\d{1,'.$maxDecimals.'})?$/D'
            : '/^\d{1,12}$/D';

        if (preg_match($pattern, $rawCurrent) !== 1) {
            $this->addError('quantity', __('refinement.exact_string_required'));

            return;
        }

        try {
            $currentBd = BigDecimal::of($rawCurrent);
            $stepBd = BigDecimal::of($stepValue);
            $isIncrement = in_array($dir, ['up', '+', 'increment'], true);

            $newBd = $isIncrement ? $currentBd->plus($stepBd) : $currentBd->minus($stepBd);

            if ($newBd->isNegative()) {
                $this->addError('quantity', __('refinement.quantity_cannot_be_negative'));

                return;
            }

            if ($maxDecimals > 0) {
                $formatted = (string) $newBd;
            } else {
                $formatted = (string) $newBd->toBigInteger();
            }

            $this->quantity = $formatted;
            $this->resetErrorBag('quantity');
        } catch (\Throwable) {
            $this->addError('quantity', __('refinement.exact_string_required'));
        }
    }
}
