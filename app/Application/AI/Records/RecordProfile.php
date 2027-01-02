<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;

enum RecordProfile: string
{
    case Records = 'records';
    case Updates = 'updates';
    case Drafts = 'drafts';
    case Catalog = 'catalog';
    case Directories = 'directories';
    case Staff = 'staff';
    case PayrollReversals = 'payroll_reversals';
    case Payroll = 'payroll';
    case Quotes = 'quotes';
    case Purchases = 'purchases';
    case Inventory = 'inventory';
    case Amendments = 'amendments';
    case Corrections = 'corrections';
    case StockOpenings = 'stock_openings';
    case Openings = 'openings';
    case Posting = 'posting';
    case Receiving = 'receiving';
    case Returns = 'returns';

    public function field(): string
    {
        return match ($this) {
            self::Records => 'record_version',
            self::Updates => 'update_version',
            self::Drafts => 'draft_version',
            self::Catalog => 'catalog_version',
            self::Directories => 'directory_version',
            self::Staff => 'staff_version',
            self::PayrollReversals => 'payroll_reversal_version',
            self::Payroll => 'payroll_version',
            self::Quotes => 'quote_version',
            self::Purchases => 'purchase_version',
            self::Inventory => 'inventory_version',
            self::Amendments => 'amendment_version',
            self::Corrections => 'correction_version',
            self::StockOpenings => 'stock_opening_version',
            self::Openings => 'opening_version',
            self::Posting => 'posting_version',
            self::Receiving => 'receiving_version',
            self::Returns => 'return_version',
        };
    }

    /** @return list<string> */
    public function actions(): array
    {
        return match ($this) {
            self::Records => ['customer.create', 'vendor.create', 'product.create', 'sale.draft', 'quotation.draft'],
            self::Updates => ['quotation.convert', 'customer.edit', 'vendor.edit'],
            self::Drafts => ['sale.edit', 'quotation.edit'],
            self::Catalog => ['product.edit'],
            self::Directories => InventoryDirectories::ACTIONS,
            self::Staff => StaffDirectory::ACTIONS,
            self::PayrollReversals => PayrollReversals::ACTIONS,
            self::Payroll => PayrollRecords::ACTIONS,
            self::Quotes => QuotationStatus::ACTIONS,
            self::Purchases => ['purchase.draft'],
            self::Inventory => StockTransfers::ACTIONS,
            self::Corrections => StockCorrections::ACTIONS,
            self::StockOpenings => [StockCorrections::OPENING],
            self::Openings => TradeOpenings::ACTIONS,
            self::Posting => InvoicePosting::ACTIONS,
            self::Receiving => PurchaseReceiving::ACTIONS,
            self::Returns => [...SaleReturns::ACTIONS, ...PurchaseReturns::ACTIONS],
            self::Amendments => ['purchase.edit'],
        };
    }

    public function posts(): bool
    {
        return in_array($this, [self::Inventory, self::Corrections, self::StockOpenings, self::Openings, self::Payroll, self::PayrollReversals, self::Posting, self::Receiving, self::Returns], true);
    }

    public function editsDraft(): bool
    {
        return $this === self::Drafts || $this === self::Amendments;
    }

    public function usesDraftSource(): bool
    {
        return $this->editsDraft() || $this === self::Posting || $this === self::Receiving;
    }

    /** @return list<string> */
    public function verbs(): array
    {
        // A changed document needs a saved draft and a new posting review.
        return $this === self::Posting || $this === self::Receiving
            ? array_values(array_diff(RecordWorkflows::VERBS, ['revise']))
            : RecordWorkflows::VERBS;
    }

    public function enabled(): bool
    {
        return config('assistant_platform.workflows_enabled') === true
            && config('assistant_platform.records_enabled') === true
            && (! in_array($this, [self::Corrections, self::StockOpenings], true) || self::Inventory->enabled())
            && ($this !== self::PayrollReversals || self::Payroll->enabled())
            && ($this !== self::Receiving || self::Amendments->enabled())
            && ($this !== self::Posting || config('assistant_platform.drafts_enabled') === true)
            && ($this !== self::Amendments || config('assistant_platform.purchases_enabled') === true)
            && ($this === self::Records || config('assistant_platform.'.$this->value.'_enabled') === true);
    }

    /** @param array<string,mixed> $input */
    public static function of(array $input): self
    {
        $matched = null;
        foreach (self::cases() as $profile) {
            if (array_key_exists($profile->field(), $input)) {
                if ($matched !== null || $input[$profile->field()] !== 1) {
                    throw new AssistantFault;
                }
                $matched = $profile;
            }
        }

        return $matched ?? throw new AssistantFault;
    }

    public static function forAction(string $action): self
    {
        foreach (self::cases() as $profile) {
            if (in_array($action, $profile->actions(), true)) {
                return $profile;
            }
        }

        throw new AssistantFault;
    }

    /** @return array<string,int> */
    public function version(): array
    {
        return ['protocol_version' => 1, $this->field() => 1];
    }
}
