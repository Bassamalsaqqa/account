<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Services\Sales\SalesActorGuard;
use App\Services\Sales\SalesProductSelection;
use Brick\Math\BigDecimal;
use Livewire\Attributes\Locked;

trait ReviewsSalesCurrency
{
    #[Locked]
    public ?string $customerCurrencyHint = null;

    #[Locked]
    public ?string $originalPrices = null;

    private function hasEnteredItems(): bool
    {
        foreach ($this->lines as $line) {
            if (! empty($line['product_id']) || trim($line['item_description'] ?? '') !== ''
                || ! preg_match('/^0+(?:\.0+)?$/D', (string) ($line['unit_price'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    private function requirePriceReviewOnCurrencyChange(): void
    {
        $this->customerCurrencyHint = null;
        // Returning to the original currency is safe only for the original prices.
        $this->originalPrices ??= $this->priceDigest((string) $this->previousCurrencyCode);
        if (! $this->hasEnteredItems() || $this->originalPrices === $this->priceDigest($this->currency_code)) {
            $this->originalPrices = null;
        }
        $this->resetErrorBag('currency_code');
    }

    private function priceDigest(string $currency): string
    {
        $prices = array_map(static fn (array $line): array => [
            $line['product_id'] ?? null, $line['product_unit_id'] ?? null,
            $line['item_description'] ?? '', $line['unit_price'] ?? '',
        ], $this->lines);

        return hash('sha256', json_encode([$currency, $prices], JSON_THROW_ON_ERROR));
    }

    private function pricesNeedReview(): bool
    {
        if ($this->originalPrices !== null && ! $this->hasEnteredItems()) {
            $this->originalPrices = null;
        }

        return $this->originalPrices !== null;
    }

    public function applyCataloguePrices(): void
    {
        $this->authorizePriceReview();
        if (! $this->pricesNeedReview()) {
            return;
        }
        if (! preg_match('/^\d{1,14}(?:\.\d{1,10})?$/D', $this->exchange_rate) || ! BigDecimal::of($this->exchange_rate)->isPositive()) {
            $this->addError('exchange_rate', __('fin1.invalid_exchange_rate'));

            return;
        }
        $prices = app(SalesProductSelection::class)->suggestedPrices($this->lines, $this->exchange_rate);
        if ($prices === null) {
            $this->addError('currency_code', __('sales.some_prices_missing'));

            return;
        }
        foreach ($prices as $i => $price) {
            $this->lines[$i]['unit_price'] = $price;
        }
        $this->finishPriceReview();
    }

    public function acceptEnteredPrices(): void
    {
        $this->authorizePriceReview(keepEntered: true);
        if ($this->pricesNeedReview()) {
            $this->finishPriceReview();
        }
    }

    private function authorizePriceReview(bool $keepEntered = false): void
    {
        $permissions = [$this->quickPartyFormPermission()];
        if ($keepEntered && $this->manualPricePermission() !== null) {
            $permissions[] = $this->manualPricePermission();
        }
        app(SalesActorGuard::class)->authorizeReadOnly($this->pageCompanyId, auth()->user(), $permissions);
        $this->assertQuickProductDraft();
    }

    private function finishPriceReview(): void
    {
        $this->originalPrices = null;
        $this->resetErrorBag(['currency_code', 'exchange_rate']);
        $this->recalculate();
    }
}
