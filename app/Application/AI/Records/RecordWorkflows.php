<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantOperations;
use App\Application\AI\Operations\SaleReceipt;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\AI\Sales\SaleQuote;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/** An editable proposal and a saved business record have separate lifetimes. */
final readonly class RecordWorkflows
{
    public const VERBS = ['capabilities', 'prepare', 'revise', 'confirm', 'cancel', 'status'];

    private const PARENT = ['operation_ref', 'review_ref', 'revision'];

    public function __construct(
        private AssistantOperations $operations,
        private MasterRecords $masters,
        private SalesDrafts $drafts,
        private QuotationConversion $conversion,
        private PartyEdits $parties,
        private ExistingDrafts $edits,
        private ProductEdits $products,
        private InventoryDirectories $directories,
        private StaffDirectory $staff,
        private PayrollReversals $payrollReversals,
        private PayrollRecords $payroll,
        private QuotationStatus $quotations,
        private PurchaseDrafts $purchases,
        private StockTransfers $transfers,
        private PurchaseEdits $amendments,
        private StockCorrections $corrections,
        private TradeOpenings $openings,
        private SaleReturns $returns,
        private PurchaseReturns $purchaseReturns,
        private InvoicePosting $posting,
        private PurchaseReceiving $receiving,
    ) {}

    public function requireEnabled(AssistantIdentity $who, RecordProfile $profile): void
    {
        if (! $profile->enabled()
            || ($who->channel === 'native' && config('mobile.merchant_api_enabled') !== true)
            || ! in_array($who->channel, ['web', 'native'], true)) {
            throw new AssistantFault(404, 'NOT_FOUND');
        }
    }

    /** @param list<string> $permissions */
    public function canHandoff(AssistantIdentity $who, array $permissions): bool
    {
        return $who->maySell($permissions) && RecordProfile::Posting->enabled()
            && in_array('sale.draft', $this->drafts->available($who, $permissions), true)
            && in_array('sale.post_credit', $this->posting->available($who, $permissions), true);
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function handoff(AssistantIdentity $who, array $input): array
    {
        return DB::transaction(function () use ($who, $input) {
            $permissions = $who->lock(true);
            $row = $this->operations->load($who, $input['operation_ref']);
            $this->operations->checkParent($row, $input, true);
            if ($row->binding !== $who->binding || $row->review_digest !== $input['review_digest']) {
                throw AssistantFault::stale();
            }
            $prior = $this->operations->claim($who, 'sale-handoff', $input);
            if ($row->state === 'committed') {
                $who->requireSale($permissions, true);
                $this->operations->attach($who, $input['request_key'], $input);

                return app(SaleReceipt::class)->recover($who, $row);
            }
            $who->requireSale($permissions);
            if (! $this->canHandoff($who, $permissions)) {
                throw AssistantFault::denied();
            }
            if ($prior) {
                $child = $this->load($who, $prior->operation_ref, RecordProfile::Records, $input);
                if ($row->state !== 'cancelled' || $child->action_family !== 'sale.draft' || $child->revision !== $prior->revision) {
                    throw AssistantFault::stale();
                }

                return $this->current($who, $child, $permissions)['card'];
            }
            $authority = $who->authority($permissions);
            $this->operations->checkParent($row, $input);
            if ($row->state !== 'awaiting_confirmation' || $row->request_key !== null || $row->authority !== $authority) {
                throw AssistantFault::stale();
            }
            $sale = $this->operations->unpack($row)['quote'];
            app(SaleQuote::class)->recheck($who->company, $who->actor, $sale);
            $form = SaleHandoff::form($who, $sale);
            $draft = $this->drafts->prepare($who, 'sale.draft', $form, SaleHandoff::selections($sale['terms'], $form));
            SaleHandoff::verify($sale, $draft);
            if (DB::table('assistant_operations')->where($who->ids())->where('operation_ref', $row->operation_ref)
                ->where('review_ref', $row->review_ref)->where('state', 'awaiting_confirmation')->whereNull('request_key')
                ->where('expires_at', '>', now('UTC'))->update(['state' => 'cancelled', 'sealed_review' => null, 'updated_at' => now()]) !== 1) {
                throw AssistantFault::stale();
            }
            $card = $this->review($who, $form, $draft, $authority, null, []);
            $this->operations->attach($who, $input['request_key'], $card);

            return $card;
        }, 3);
    }

    /** @param list<string> $permissions */
    public function service(AssistantIdentity $who, string $action, array $permissions, bool $view = false): MasterRecords|PartyEdits|ProductEdits|InventoryDirectories|StaffDirectory|DocumentRecord|PostedRecord
    {
        $service = match ($action) {
            'customer.create', 'vendor.create', 'product.create' => $this->masters,
            'sale.draft', 'quotation.draft' => $this->drafts,
            'quotation.convert' => $this->conversion,
            'customer.edit', 'vendor.edit' => $this->parties,
            // Keep the single-use command proof inside this approval or recovery.
            'purchase.receive_unpaid' => clone $this->receiving,
            'sale.post_credit' => clone $this->posting,
            'sale.edit', 'quotation.edit' => $this->edits,
            'product.edit' => $this->products,
            'purchase.draft' => $this->purchases,
            'stock.transfer' => $this->transfers,
            'customer.opening', 'vendor.opening' => $this->openings,
            'sale.return' => $this->returns,
            'purchase.return' => $this->purchaseReturns,
            'stock.increase', 'stock.increase_priced', 'stock.decrease', 'stock.damage', 'stock.dispose', StockCorrections::OPENING => $this->corrections,
            'purchase.edit' => $this->amendments,
            'employee.advance.reverse', 'salary.entry.reverse', 'salary.payment.reverse' => clone $this->payrollReversals,
            'employee.advance', 'salary.entry', 'salary.payment' => $this->payroll,
            'employee.create', 'employee.edit' => $this->staff,
            'unit.create', 'unit.edit', 'warehouse.create', 'warehouse.edit' => $this->directories,
            'quotation.mark_sent', 'quotation.reopen', 'quotation.accept', 'quotation.reject' => $this->quotations,
            default => throw AssistantFault::denied(),
        };
        if (! in_array($action, $service->available($who, $permissions, $view), true)) {
            throw AssistantFault::denied();
        }

        return $service;
    }

    /** @param array<string,mixed> $input */
    public function load(AssistantIdentity $who, string $ref, RecordProfile $profile, array $input): stdClass
    {
        $row = DB::table('assistant_operations')->where($who->ids())->where('workspace', $who->workspace())
            ->where('channel', $who->channel)->where('operation_ref', $ref)
            ->whereIn('action_family', $profile->actions())
            ->lockForUpdate()->first() ?? throw AssistantFault::denied();
        if ($profile === RecordProfile::PayrollReversals) {
            self::requireIndependentPayrollIds($who, $input);
        }
        if ($profile->usesDraftSource()) {
            // The source ID is absent from confirmation, cancellation and recovery.
            // Keep collision checks after cancellation has erased the private form.
            $digest = $row->draft_source_ref === null ? $row->draft_source_digest : hash('sha256', $row->draft_source_ref);
            if (! is_string($digest)) {
                throw AssistantFault::unavailable();
            }
            foreach (Arr::only($input, ['operation_ref', 'review_ref', 'request_key', 'client_event_id', 'lookup_id']) as $id) {
                if (hash_equals($digest, hash('sha256', $id))) {
                    throw new AssistantFault;
                }
            }
        }

        return $row;
    }

    /** Reject aliases even after cancellation has erased the private review.
     * @param array<string,mixed> $input */
    private static function requireIndependentPayrollIds(AssistantIdentity $who, array $input): void
    {
        $ids = array_values(Arr::only($input, ['operation_ref', 'review_ref', 'request_key', 'client_event_id', 'lookup_id']));
        $priorRequests = DB::table('assistant_operation_requests')->where($who->ids())
            ->whereIn('request_key', $ids)->select('operation_ref');
        $collision = DB::table('assistant_operations')->where($who->ids())->where('workspace', $who->workspace())
            ->where('channel', $who->channel)->whereIn('action_family', PayrollRecords::ACTIONS)
            ->where(function ($query) use ($ids, $priorRequests) {
                $query->whereIn('operation_ref', $priorRequests)
                    ->orWhereIn('operation_ref', $ids)->orWhereIn('review_ref', $ids)
                    ->orWhereIn('request_key', $ids)->orWhereIn('client_event_id', $ids);
            })->lockForUpdate()->first();
        if ($collision) {
            throw AssistantFault::conflict();
        }
    }

    /** @param list<string> $permissions
     * @return array<string,mixed> */
    private function capabilities(AssistantIdentity $who, RecordProfile $profile, array $permissions): array
    {
        $actions = ! $profile->enabled() ? [] : match ($profile) {
            RecordProfile::Records => [...$this->masters->available($who, $permissions), ...$this->drafts->available($who, $permissions)],
            RecordProfile::Updates => [...$this->conversion->available($who, $permissions), ...$this->parties->available($who, $permissions)],
            RecordProfile::Drafts => $this->edits->available($who, $permissions),
            RecordProfile::Catalog => $this->products->available($who, $permissions),
            RecordProfile::Directories => $this->directories->available($who, $permissions),
            RecordProfile::Staff => $this->staff->available($who, $permissions),
            RecordProfile::PayrollReversals => $this->payrollReversals->available($who, $permissions),
            RecordProfile::Payroll => $this->payroll->available($who, $permissions),
            RecordProfile::Quotes => $this->quotations->available($who, $permissions),
            RecordProfile::Purchases => $this->purchases->available($who, $permissions),
            RecordProfile::Receiving => $this->receiving->available($who, $permissions),
            RecordProfile::Posting => $this->posting->available($who, $permissions),
            RecordProfile::Openings => $this->openings->available($who, $permissions),
            RecordProfile::Returns => [...$this->returns->available($who, $permissions), ...$this->purchaseReturns->available($who, $permissions)],
            RecordProfile::Corrections, RecordProfile::StockOpenings => array_values(array_intersect(
                $profile->actions(), $this->corrections->available($who, $permissions),
            )),
            RecordProfile::Inventory => $this->transfers->available($who, $permissions),
            RecordProfile::Amendments => $this->amendments->available($who, $permissions),
        };

        return $profile->version() + $who->labels() + ['kind' => 'record_capabilities', 'actions' => $actions];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function handle(AssistantIdentity $who, string $verb, array $input, ?string &$recordStatus = null): array
    {
        if (! in_array($who->channel, ['web', 'native'], true)) {
            throw AssistantFault::denied();
        }
        if ($verb === 'confirm') {
            return RecordApproval::confirm($who, $input, $recordStatus);
        }
        $profile = RecordProfile::of($input);
        if (! in_array($verb, $profile->verbs(), true)
            && ! ($verb === 'open' && $profile->editsDraft())
            && ! ($verb === 'menu' && $profile === RecordProfile::Records)) {
            throw new AssistantFault;
        }
        $work = ! in_array($verb, ['cancel', 'status'], true);
        if ($work) {
            $this->requireEnabled($who, $profile);
        }

        return DB::transaction(function () use ($who, $verb, $input, $work, $profile, &$recordStatus) {
            $permissions = $who->lock($work);
            if ($verb === 'capabilities') {
                return $this->capabilities($who, $profile, $permissions);
            }
            if ($verb === 'menu') {
                if ($who->channel !== 'web' || $profile !== RecordProfile::Records) {
                    throw AssistantFault::denied();
                }
                $cards = [];
                foreach ($input['profiles'] as $name) {
                    $cards[] = $this->capabilities($who, RecordProfile::from($name), $permissions);
                }

                return $profile->version() + ['menu_version' => 1, 'kind' => 'record_menu', 'cards' => $cards];
            }
            if ($profile->editsDraft() && $verb === 'open') {
                $editor = $this->service($who, $input['action'], $permissions);
                if (! $editor instanceof ExistingDrafts && ! $editor instanceof PurchaseEdits) {
                    throw AssistantFault::denied();
                }

                return $profile->version() + ['kind' => 'draft_source', 'company_id' => $who->company->public_id]
                    + $editor->open($who, $input['action'], $input['source']);
            }
            $row = isset($input['operation_ref']) ? $this->load($who, $input['operation_ref'], $profile, $input) : null;
            if ($verb === 'status' && $row) {
                return $this->status($who, $row, $input, $permissions, $recordStatus);
            }
            if ($profile === RecordProfile::PayrollReversals && $verb === 'prepare') {
                self::requireIndependentPayrollIds($who, $input);
            }
            $prior = $this->operations->claim($who, $profile->value.'/'.$verb, $input);
            if ($verb === 'cancel' && $row) {
                $this->operations->checkParent($row, $input, true);
                if ($row->state === 'committed') {
                    return $this->result($who, $row, [], $permissions, $recordStatus);
                }
                $this->service($who, $row->action_family, $permissions, true);
                if ($row->request_key !== null || ! in_array($row->state, ['awaiting_confirmation', 'cancelled'], true)) {
                    throw AssistantFault::conflict();
                }
                DB::table('assistant_operations')->where($who->ids())->where('operation_ref', $row->operation_ref)
                    ->whereNull('request_key')->update(['state' => 'cancelled', 'sealed_review' => null, 'updated_at' => now()]);
                $this->operations->attach($who, $input['request_key'], $input);

                return $profile->version() + Arr::only($input, self::PARENT) + ['kind' => 'record_status', 'state' => 'cancelled'];
            }
            if (! in_array($verb, ['prepare', 'revise'], true) || $profile !== RecordProfile::forAction($input['action'])) {
                throw AssistantFault::denied();
            }
            $service = $this->service($who, $input['action'], $permissions);
            if ($prior) {
                $saved = $this->load($who, $prior->operation_ref, $profile, $input);
                if ($saved->revision !== $prior->revision || $saved->action_family !== $input['action']) {
                    throw AssistantFault::stale();
                }

                // Recover a lost edit with its original expiry. This never renews the approval.
                return $this->current($who, $saved, $permissions, $verb === 'revise')['card'];
            }
            $previous = null;
            if ($row) {
                // An exact edit can request a fresh review after expiry. Saving never can.
                $this->operations->checkParent($row, $input, true);
                if ($row->action_family !== $input['action']) {
                    throw AssistantFault::stale();
                }
                $previous = $this->current($who, $row, $permissions, true);
            }
            // Saved edits reload the source receipt each time. Carry every
            // discarded source position forward, including across lost replies.
            $reselect = $input['reselect_lines'] ?? [];
            $quote = match (true) {
                $service instanceof SalesDrafts => $service->prepare($who, $input['action'], $input['form'], $previous['quote']['private']['handoff'] ?? [], $reselect),
                $service instanceof ExistingDrafts => $service->prepare($who, $input['action'], $input['form'],
                    array_values(array_unique([...($previous['quote']['private']['reselect_lines'] ?? []), ...$reselect]))),
                $service instanceof StaffDirectory => $service->prepare($who, $input['action'], $input['form'], $previous['quote']['private']['source'] ?? null),
                $service instanceof PayrollReversals => $service->prepare($who, $input['action'], $input['form'], $previous['quote'] ?? null),
                $service instanceof PayrollRecords => $service->prepare($who, $input['action'], $input['form'], $previous['quote']['terms']['employee'] ?? null),
                default => $service->prepare($who, $input['action'], $input['form']),
            };
            if ($previous) {
                $this->checkSelections($previous['quote'], $quote);
            }
            $card = $this->review($who, $input['form'], $quote, $who->authority($permissions), $row, $previous ? AssistantOperations::retire($previous) : []);
            $this->operations->attach($who, $input['request_key'], $card);

            return $card;
        }, 3);
    }

    /** The same selector must retain its identity even if another line is removed.
     * @param array<string,mixed> $oldQuote
     * @param array<string,mixed> $newQuote */
    private function checkSelections(array $oldQuote, array $newQuote): void
    {
        $before = $oldQuote['terms'];
        $after = $newQuote['terms'];
        if (in_array($newQuote['action'], PurchaseReturns::ACTIONS, true)) {
            PurchaseReturns::checkSelections($oldQuote, $newQuote);

            return;
        }

        if (in_array($newQuote['action'], SaleReturns::ACTIONS, true)) {
            SaleReturns::checkSelections($oldQuote, $newQuote);

            return;
        }
        if (in_array($newQuote['action'], PayrollReversals::ACTIONS, true)) {
            PayrollReversals::checkSelections($oldQuote, $newQuote);

            return;
        }
        if (in_array($newQuote['action'], PayrollRecords::ACTIONS, true)) {
            PayrollRecords::checkSelections($oldQuote, $newQuote);

            return;
        }
        if (in_array($newQuote['action'], TradeOpenings::ACTIONS, true)) {
            TradeOpenings::checkSelections($oldQuote, $newQuote);

            return;
        }
        if (in_array($newQuote['action'], [...StockCorrections::ACTIONS, StockCorrections::OPENING], true)) {
            StockCorrections::checkSelections($oldQuote, $newQuote);

            return;
        }
        if ($newQuote['action'] === 'stock.transfer') {
            StockTransfers::checkSelections($oldQuote, $newQuote);

            return;
        }
        if ($newQuote['action'] === 'purchase.edit') {
            PurchaseEdits::checkSelections($oldQuote, $newQuote);

            return;
        }
        if ($newQuote['action'] === 'purchase.draft') {
            PurchaseDraftMatch::checkSelections($oldQuote, $newQuote);

            return;
        }
        if (in_array($newQuote['action'], QuotationStatus::ACTIONS, true)) {
            if ($oldQuote !== $newQuote) {
                throw AssistantFault::stale();
            }

            return;
        }
        if (in_array($newQuote['action'], InventoryDirectories::ACTIONS, true)
            || in_array($newQuote['action'], StaffDirectory::ACTIONS, true)) {
            if ($before['code'] !== $after['code'] || $before['before'] !== $after['before']
                || $oldQuote['private'] !== $newQuote['private']) {
                throw AssistantFault::stale();
            }

            return;
        }
        if ($newQuote['action'] === 'product.edit') {
            if ($before['sku'] !== $after['sku'] || $oldQuote['private'] !== $newQuote['private']) {
                throw AssistantFault::stale();
            }

            return;
        }
        if (in_array($newQuote['action'], ['sale.edit', 'quotation.edit'], true)) {
            // Reselection belongs to the proposal. It can discard more source
            // pins, but cannot restore one or change the source evidence.
            $mutable = ['proposed', 'reselect_lines'];
            if ($before['source'] !== $after['source']
                || array_diff($oldQuote['private']['reselect_lines'] ?? [], $newQuote['private']['reselect_lines'] ?? [])
                || Arr::except($oldQuote['private'], $mutable) !== Arr::except($newQuote['private'], $mutable)) {
                throw AssistantFault::stale();
            }
            // Apply the same line identity checks used for creating a new draft.
            $this->checkSelections($oldQuote['private']['proposed'], $newQuote['private']['proposed']);

            return;
        }
        if (in_array($newQuote['action'], ['customer.edit', 'vendor.edit'], true)) {
            $same = ['party', 'code', 'before', 'currency'];
            if (Arr::only($before, $same) !== Arr::only($after, $same)
                || $oldQuote['private']['source'] !== $newQuote['private']['source']) {
                throw AssistantFault::stale();
            }

            return;
        }
        if ($newQuote['action'] === 'quotation.convert') {
            // A revision may change the warehouse and refresh the draft dates only.
            $same = ['source', 'customer', 'currency', 'document_locale', 'lines', 'subtotal', 'tax_amount', 'total'];
            if ($before['form']['quotation_number'] !== $after['form']['quotation_number']
                || Arr::only($before, $same) !== Arr::only($after, $same)
                || $oldQuote['private']['lines'] !== $newQuote['private']['lines']
                || $oldQuote['private']['customer_snapshot'] !== $newQuote['private']['customer_snapshot']
                || $oldQuote['private']['company_snapshot'] !== $newQuote['private']['company_snapshot']
                || ($before['form']['warehouse'] === $after['form']['warehouse'] && $before['warehouse']['id'] !== $after['warehouse']['id'])) {
                throw AssistantFault::stale();
            }

            return;
        }
        if (isset($before['unit']) && $before['unit_code'] === $after['unit_code'] && $before['unit']['id'] !== $after['unit']['id']) {
            throw AssistantFault::stale();
        }
        foreach (['customer', 'warehouse'] as $field) {
            if (isset($before[$field]) && $before['form'][$field] === $after['form'][$field] && $before[$field]['id'] !== ($after[$field]['id'] ?? null)) {
                throw AssistantFault::stale();
            }
        }
        if (isset($after['form']['lines'])) {
            SalesDraftMatch::preserveConversions($before, SalesDrafts::receiptEvidence($oldQuote), $newQuote);
        }
        foreach ($after['form']['lines'] ?? [] as $i => $line) {
            foreach ($before['form']['lines'] as $j => $old) {
                $sameProduct = SalesDraftMatch::sameSelector($before, $newQuote, $j, $i);
                $sameUnit = $old['unit_code'] === $line['unit_code'] && ($sameProduct || $line['unit_code'] !== null);
                $sameTax = $old['tax_code'] !== null && $old['tax_code'] === $line['tax_code'];
                if (($sameTax && $oldQuote['private']['data']['lines'][$j]['tax_rate_id'] !== $newQuote['private']['data']['lines'][$i]['tax_rate_id'])
                    || ($sameProduct && $before['lines'][$j]['product']['id'] !== $after['lines'][$i]['product']['id'])
                    || ($sameUnit && $before['lines'][$j]['unit']['id'] !== $after['lines'][$i]['unit']['id'])) {
                    throw AssistantFault::stale();
                }
            }
        }
    }

    /** @param array<string,mixed> $form
     * @param array<string,mixed> $quote
     * @param list<array<string,mixed>> $retired
     * @return array<string,mixed> */
    private function review(AssistantIdentity $who, array $form, array $quote, string $authority, ?stdClass $row, array $retired): array
    {
        $terms = Arr::only($quote, ['action', 'terms']);
        $expires = now('UTC')->addMinutes(5);
        $identity = ['operation_ref' => $row->operation_ref ?? (string) Str::uuid(), 'review_ref' => (string) Str::uuid(),
            'revision' => ($row->revision ?? 0) + 1, 'state' => 'awaiting_confirmation', 'review_digest' => Json::computeDigest($terms)];
        $profile = RecordProfile::forAction($quote['action']);
        $card = $profile->version() + $who->labels() + $terms + $identity + ['kind' => 'record_review', 'action_ref' => SaleCandidates::token(),
            'expires_at' => $expires->toIso8601ZuluString()];
        $values = $identity + ['binding' => $who->binding, 'action_family' => $quote['action'], 'authority' => $authority,
            'updated_at' => now(), 'expires_at' => $expires, 'sealed_review' => Crypt::encryptString(json_encode(
                compact('form', 'quote', 'card', 'retired'), JSON_THROW_ON_ERROR))];
        if ($profile->usesDraftSource()) {
            $values['draft_source_digest'] = hash('sha256', $card['terms']['source']['operation_ref']);
        }
        if ($row) {
            if (DB::table('assistant_operations')->where($who->ids())->where('operation_ref', $row->operation_ref)
                ->where('review_ref', $row->review_ref)->where('state', 'awaiting_confirmation')->whereNull('request_key')->update($values) !== 1) {
                throw AssistantFault::stale();
            }
        } else {
            DB::table('assistant_operations')->insert($who->ids() + $values + [
                'channel' => $who->channel, 'workspace' => $who->workspace(), 'created_at' => now(),
            ]);
        }

        return $card;
    }

    /** @param list<string> $permissions
     * @return array<string,mixed> */
    public function current(AssistantIdentity $who, stdClass $row, array $permissions, bool $expiredAllowed = false): array
    {
        if ($who->binding !== $row->binding) {
            throw AssistantFault::stale();
        }
        $saved = $this->unpack($row, $expiredAllowed);
        if (RecordProfile::forAction($row->action_family) === RecordProfile::Drafts) {
            $terms = $saved['card']['terms'];
            ExistingDrafts::requirePriceAccess($permissions, $terms['before']['form'], $terms['after']['form']);
        }
        if (! hash_equals($row->authority, $who->authority($permissions))) {
            throw AssistantFault::stale();
        }

        return $saved;
    }

    /** @return array<string,mixed> */
    private function unpack(stdClass $row, bool $expiredAllowed): array
    {
        if ($row->state !== 'awaiting_confirmation' || ! $row->sealed_review || $row->request_key !== null) {
            throw AssistantFault::stale();
        }
        $saved = json_decode(Crypt::decryptString($row->sealed_review), true, flags: JSON_THROW_ON_ERROR);
        $card = $saved['card'];
        $this->operations->checkParent($row, $card, $expiredAllowed);
        $profile = RecordProfile::forAction($row->action_family);
        if (RecordProfile::of($card) !== $profile
            || ($profile->usesDraftSource() && $row->draft_source_digest !== hash('sha256', $card['terms']['source']['operation_ref']))
            || $card['operation_ref'] !== $row->operation_ref || $card['action'] !== $row->action_family
            || $card['review_digest'] !== $row->review_digest || $card['terms'] !== $saved['quote']['terms']
            || $card['action'] !== $saved['quote']['action'] || $card['kind'] !== 'record_review'
            || Json::computeDigest(Arr::only($card, ['action', 'terms'])) !== $row->review_digest) {
            throw AssistantFault::unavailable();
        }

        return $saved;
    }

    /** @param array<string,mixed> $input
     * @param  list<string>  $permissions
     *
     * @param-out string $recordStatus
     *
     * @return array<string,mixed> */
    public function result(AssistantIdentity $who, stdClass $row, array $input, array $permissions, ?string &$recordStatus): array
    {
        $service = $this->service($who, $row->action_family, $permissions, true);
        $saved = RecordReceipt::verified($who, $row, $input);
        $card = $saved['card'];
        $recordStatus = self::lifecycle($service, $who, $card['action'], $saved['terms'], $card['record'], $row->request_key, $saved['line_evidence'] ?? []);
        if ($recordStatus === 'draft' && ExistingDrafts::superseded($who, $row->operation_ref)) {
            $recordStatus = 'changed';
        }

        return $card;
    }

    public static function key(string $requestKey): string
    {
        return 'assistant-record:'.$requestKey;
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     * @param  array<mixed>  $evidence
     */
    public static function lifecycle(
        MasterRecords|PartyEdits|ProductEdits|InventoryDirectories|StaffDirectory|DocumentRecord|PostedRecord $service,
        AssistantIdentity $who, string $action, array $terms, array $record, string $requestKey, array $evidence,
    ): string {
        if ($service instanceof PostedRecord) {
            $key = self::key($requestKey);
            $returnsGoods = $service instanceof SaleReturns || $service instanceof PurchaseReturns;
            if (($returnsGoods && StockEvidence::exists($who->company->id, $key))
                || (! $service instanceof SaleReturns && SaleReturns::hasEvidence($who->company->id, $key))
                || (! $service instanceof PurchaseReturns && PurchaseReturns::hasEvidence($who->company->id, $key))) {
                throw AssistantFault::unavailable();
            }
            if (! $service instanceof PayrollReversals && PayrollReversals::hasEvidence($who->company->id, $key)) {
                throw AssistantFault::unavailable();
            }
            if (! $service instanceof PayrollRecords && PayrollRecords::hasEvidence($who->company->id, $key)) {
                throw AssistantFault::unavailable();
            }
            if (! $service instanceof TradeOpenings && TradeOpenings::hasEvidence($who->company->id, $key)) {
                throw AssistantFault::unavailable();
            }
            if (! $service instanceof DocumentPosting && DocumentPosting::hasEvidence($who->company->id, $key)) {
                throw AssistantFault::unavailable();
            }
            $status = $service instanceof DocumentPosting
                ? $service->lifecycle($who, $action, $terms, $record, $key, $evidence)
                : $service->lifecycle($who, $action, $terms, $record, $key);
            if ($status !== 'posted' && ! (($service instanceof TradeOpenings || $service instanceof PayrollRecords) && $status === 'reversed')
                && ! (($returnsGoods || $service instanceof DocumentPosting) && $status === 'void')) {
                throw AssistantFault::unavailable();
            }

            return $status;
        }

        return $service instanceof DocumentRecord
            ? $service->lifecycle($who, $action, $terms, $record, $evidence)
            : $service->lifecycle($who, $action, $terms, $record);
    }

    /** @param array<string,mixed> $input */
    public function otherEvidence(AssistantIdentity $who, array $input): bool
    {
        if ($this->operations->otherEvidence($who, $input)) {
            return true;
        }
        if (! RecordProfile::of($input)->posts()) {
            return false;
        }

        // Claims are per actor, but all posting profiles share the company key space.
        $key = self::key($input['request_key']);

        return DocumentPosting::hasEvidence($who->company->id, $key)
            || SaleReturns::hasEvidence($who->company->id, $key)
            || PurchaseReturns::hasEvidence($who->company->id, $key)
            || PayrollReversals::hasEvidence($who->company->id, $key)
            || PayrollRecords::hasEvidence($who->company->id, $key)
            || TradeOpenings::hasEvidence($who->company->id, $key)
            || StockEvidence::exists($who->company->id, $key);
    }

    /** @param array<string,mixed> $input
     * @param list<string> $permissions
     * @return array<string,mixed> */
    private function status(AssistantIdentity $who, stdClass $row, array $input, array $permissions, ?string &$recordStatus): array
    {
        if ($row->state === 'committed') {
            return $this->result($who, $row, $input, $permissions, $recordStatus);
        }
        $this->service($who, $row->action_family, $permissions, true);
        $identity = Arr::only($input, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']);
        $version = RecordProfile::of($input)->version();
        $result = $version + $identity + ['kind' => 'record_status', 'company_id' => $who->company->public_id,
            'checked_at' => now('UTC')->toIso8601ZuluString()];
        // Withdrawal retires the review. It cannot disprove a conflicting posting.
        if ($this->otherEvidence($who, $input)
            || DB::table('assistant_operation_requests')->where($who->ids())->where('request_key', $input['request_key'])->lockForUpdate()->first()) {
            return $result + ['state' => 'unknown'];
        }
        if ($row->state === 'cancelled' && $row->request_key === null) {
            return $result + ['state' => 'cancelled'];
        }
        if ($row->state === 'awaiting_confirmation' && ! $row->request_key) {
            $saved = $this->unpack($row, true);
            $base = $version + Arr::except($identity, ['payload_digest']);
            foreach ($saved['retired'] as $proof) {
                if (hash_equals(Json::computeDigest($base + $proof), $input['payload_digest'])) {
                    return $result + ['state' => 'cancelled'];
                }
            }
            $card = $saved['card'];
            $proof = Arr::only($card, ['review_ref', 'revision', 'review_digest', 'action_ref']);
            if (hash_equals(Json::computeDigest($base + $proof), $input['payload_digest'])) {
                return $result + ['state' => 'known_absent', 'lookup_id' => $input['lookup_id']]
                    + Arr::only($card, ['review_ref', 'revision', 'review_digest', 'expires_at']);
            }
        }

        return $result + ['state' => 'unknown'];
    }
}
