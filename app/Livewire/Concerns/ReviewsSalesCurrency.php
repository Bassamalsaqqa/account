<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Services\Sales\SalesActorGuard;
use App\Services\Sales\SalesProductSelection;
use App\Support\Tenancy\CompanyContext;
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
            if (! empty($line['product_id']) || trim($line['item_description']) !== ''
                || ! preg_match('/^0+(?:\.0+)?$/D', (string) $line['unit_price'])) {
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
        $this->resetErrorBag('currency_code');
    }

    public function updatingExchangeRate(): void
    {
        if ($this->previousCurrencyCode === app(CompanyContext::class)->company()->base_currency_code
            || ! $this->hasPriceExchangeRate(showError: false)) {
            return;
        }

        foreach ($this->lines as $line) {
            if (! empty($line['product_id'])) {
                $this->originalPrices ??= $this->priceDigest((string) $this->previousCurrencyCode);

                return;
            }
        }
    }

    public function updatedExchangeRate(): void
    {
        // An empty draft can skip total calculation. Clear stale rate errors even then.
        $this->resetErrorBag('exchange_rate');
        if ($this->getErrorBag()->first('quickProduct') === __('fin1.invalid_exchange_rate')) {
            $this->resetErrorBag('quickProduct');
        }
        $this->recalculate();
    }

    private function priceDigest(string $currency): string
    {
        $prices = array_map(static fn (array $line): array => [
            $line['product_id'] ?? null, $line['product_unit_id'] ?? null,
            $line['item_description'], $line['unit_price'],
        ], $this->lines);

        $rate = $currency === app(CompanyContext::class)->company()->base_currency_code
            ? '1'
            : ($this->hasPriceExchangeRate(showError: false)
                ? (string) BigDecimal::of($this->exchange_rate)->stripTrailingZeros()
                : null);

        return hash('sha256', json_encode([$currency, $rate, $prices], JSON_THROW_ON_ERROR));
    }

    private function pricesNeedReview(): bool
    {
        if ($this->originalPrices !== null && (! $this->hasEnteredItems()
            || $this->originalPrices === $this->priceDigest($this->currency_code))) {
            $this->originalPrices = null;

            // A blocked save or catalogue refresh can share this field with other errors.
            $errors = $this->getErrorBag();
            if ($errors->has('currency_code')) {
                $previous = $errors->get('currency_code');
                $errors->forget('currency_code');
                foreach (array_diff($previous, [__('sales.check_prices'), __('sales.some_prices_missing')]) as $message) {
                    $errors->add('currency_code', $message);
                }
            }
        }

        return $this->originalPrices !== null;
    }

    private function hasPriceExchangeRate(bool $showError = true): bool
    {
        if (preg_match('/^\d{1,14}(?:\.\d{1,10})?$/D', $this->exchange_rate)
            && BigDecimal::of($this->exchange_rate)->isPositive()) {
            foreach (['exchange_rate', 'quickProduct'] as $field) {
                if ($this->getErrorBag()->first($field) === __('fin1.invalid_exchange_rate')) {
                    $this->resetErrorBag($field);
                }
            }

            return true;
        }
        if ($showError) {
            $this->addError('exchange_rate', __('fin1.invalid_exchange_rate'));
        }

        return false;
    }

    public function applyCataloguePrices(): void
    {
        $this->authorizePriceReview();
        if (! $this->pricesNeedReview()) {
            return;
        }
        if (! $this->hasPriceExchangeRate()) {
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
        if ($keepEntered) {
            $permissions = [...$permissions, ...$this->manualPricePermissions()];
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
