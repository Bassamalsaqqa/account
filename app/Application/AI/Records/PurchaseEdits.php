<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Actions\Purchasing\UpdatePurchaseDraftAction;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\Platform\SupportViewContext;
use App\Models\Purchase;
use App\Services\Purchasing\PurchaseDraftBuilder;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class PurchaseEdits implements DocumentRecord
{
    private const ACTION = 'purchase.edit';

    private const DRAFT = 'purchase.draft';

    private const UUID_V4 = '/\A[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/';

    public function __construct(private PurchaseDrafts $drafts) {}

    /** @param list<string> $permissions */
    public static function enabled(array $permissions): bool
    {
        return in_array('purchasing.purchase.edit_draft', $permissions, true)
            && RecordProfile::forAction(self::ACTION)->enabled();
    }

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        return $this->drafts->available($who, $permissions, $viewOnly) && ($viewOnly || self::enabled($permissions))
            ? [self::ACTION] : [];
    }

    /** @return array{action:string,source:array{id:string,number:null,operation_ref:string},terms:array<string,mixed>} */
    public function open(AssistantIdentity $who, string $action, string $source): array
    {
        $loaded = $this->loadSource($who, $action, $source);

        return ['action' => $action, 'source' => $loaded['source'], 'terms' => $loaded['original']['terms']];
    }

    /**
     * The operation lock precedes the successor check. Rebuild even removed lines so
     * a replacement cannot hide a changed conversion, identity snapshot or selector.
     *
     * @return array{purchase:Purchase,source:array{id:string,number:null,operation_ref:string},original:array<string,mixed>,digest:string,receipt_hash:string}
     */
    private function loadSource(AssistantIdentity $who, string $action, string $source): array
    {
        if ($action !== self::ACTION || ! preg_match(self::UUID_V4, $source)) {
            throw new InvalidArgumentException;
        }
        $company = $this->drafts->authorizeEdit($who);
        $receipt = $this->sourceReceipt($who, $source, true);
        $record = $receipt['record'];
        $terms = $receipt['terms'];
        $purchase = Purchase::where('company_id', $company->id)->where('created_by', $who->actor->id)
            ->where('public_id', $record['id'])->lockForUpdate()->first();
        if (! $purchase || $purchase->public_id !== $record['id']
            || ($purchase->updated_by !== null && $purchase->updated_by !== $who->actor->id)) {
            throw new AuthorizationException;
        }
        $today = now($company->timezone)->toDateString();
        if ($purchase->getRawOriginal('purchase_date') !== $today || ($terms['purchase_date'] ?? null) !== $today) {
            throw AssistantFault::stale();
        }
        $evidence = $receipt['evidence'];
        if (! $purchase->isDraft() || $purchase->currency_code !== 'ILS' || ! is_array($terms['form'] ?? null)
            || PurchaseDraftMatch::status($purchase, $terms, $evidence) !== 'draft') {
            throw new InvalidArgumentException;
        }
        $original = $this->drafts->prepareForEdit($who, $purchase, $terms['form']);
        if ($original['terms'] !== $terms || PurchaseDrafts::receiptEvidence($original) !== $evidence) {
            throw AssistantFault::stale();
        }

        return ['purchase' => $purchase, 'original' => $original, 'digest' => $receipt['digest'], 'receipt_hash' => $receipt['receipt_hash'],
            'source' => ['id' => $purchase->public_id, 'number' => null, 'operation_ref' => $source]];
    }

    /** @return array{purchase:Purchase,source:array{id:string,number:null,operation_ref:string},original:array<string,mixed>,digest:string,receipt_hash:string} */
    public function forReceiving(AssistantIdentity $who, string $source): array
    {
        return $this->loadSource($who, self::ACTION, $source);
    }

    /** @return array{record:array<string,mixed>,terms:array<string,mixed>,digest:string,evidence:array<mixed>,receipt_hash:string} */
    public function postedSource(AssistantIdentity $who, string $source): array
    {
        if (! preg_match(self::UUID_V4, $source)) {
            throw new InvalidArgumentException;
        }
        $receipt = $this->sourceReceipt($who, $source, false);
        $status = $this->drafts->lifecycle($who, self::DRAFT, $receipt['terms'], $receipt['record'], $receipt['evidence']);
        if (! in_array($status, ['posted', 'cancelled'], true)) {
            throw AssistantFault::unavailable();
        }

        return $receipt;
    }

    /** @return array{record:array<string,mixed>,terms:array<string,mixed>,digest:string,evidence:array<mixed>,receipt_hash:string} */
    private function sourceReceipt(AssistantIdentity $who, string $source, bool $latest): array
    {
        $row = DB::table('assistant_operations')->where($who->ids())->where('workspace', $who->workspace())
            ->where('channel', $who->channel)->where('operation_ref', $source)->where('state', 'committed')
            ->whereIn('action_family', [self::DRAFT, self::ACTION])->lockForUpdate()->first();
        if (! $row || $row->operation_ref !== $source) {
            throw new AuthorizationException;
        }
        if ($latest && ExistingDrafts::superseded($who, $source)) {
            throw AssistantFault::stale();
        }
        $saved = RecordReceipt::verified($who, $row);
        $record = $saved['card']['record'];
        if (! is_string($record['id'] ?? null) || ! Str::isUlid($record['id'])
            || ! array_key_exists('number', $record) || $record['number'] !== null) {
            throw new InvalidArgumentException;
        }
        $terms = $saved['terms'];
        if ($row->action_family === self::ACTION) {
            $terms = self::after($terms, $record);
            if ($row->draft_source_ref === $source) {
                throw new InvalidArgumentException;
            }
        }

        return ['record' => $record, 'terms' => $terms, 'digest' => $row->review_digest,
            'evidence' => $saved['line_evidence'] ?? [], 'receipt_hash' => hash('sha256', json_encode($saved, JSON_THROW_ON_ERROR))];
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array<string,mixed>
     */
    public function prepare(AssistantIdentity $who, string $action, array $form): array
    {
        if (count($form) !== 2 || ! is_string($form['source'] ?? null) || ! is_array($form['proposed'] ?? null)) {
            throw new InvalidArgumentException;
        }
        $loaded = $this->loadSource($who, $action, $form['source']);
        $purchase = $loaded['purchase'];
        $original = $loaded['original'];
        $proposed = $this->drafts->prepareForEdit($who, $purchase, $form['proposed']);
        $before = $original['terms'];
        $after = $proposed['terms'];
        if ($before['vendor']['id'] !== $after['vendor']['id']
            || $before['form']['document_locale'] !== $after['form']['document_locale']
            || self::intent($original) === self::intent($proposed)) {
            throw new InvalidArgumentException;
        }
        self::checkProposal($original, $proposed);

        $purchase->load(['landedCostAllocations' => fn ($costs) => $costs->lockForUpdate()]);

        return ['action' => $action, 'terms' => ['source' => $loaded['source'], 'before' => $before, 'after' => $after],
            'private' => ['target_id' => $purchase->id, 'source_operation_ref' => $form['source'],
                'source_receipt_digest' => $loaded['digest'], 'source_revision' => hash('sha256', json_encode([
                    $purchase->getRawOriginal(), $purchase->lines->map(fn ($line) => $line->getRawOriginal())->all(),
                ], JSON_THROW_ON_ERROR)),
                'draft_revision' => app(PurchaseDraftBuilder::class)->revision($purchase),
                'original' => $original['private'], 'proposed' => $proposed]];
    }

    /**
     * Selector aliases and decimal padding alone do not change the document.
     *
     * @param  array<string,mixed>  $quote
     * @return array<string,mixed>
     */
    private static function intent(array $quote): array
    {
        $data = $quote['private']['data'];
        foreach ($data['lines'] as $i => $line) {
            $data['lines'][$i]['quantity'] = (string) BigDecimal::of($line['quantity'])->strippedOfTrailingZeros();
        }

        return $data;
    }

    /**
     * @param  array<string,mixed>  $oldQuote
     * @param  array<string,mixed>  $newQuote
     */
    public static function checkSelections(array $oldQuote, array $newQuote): void
    {
        if ($oldQuote['terms']['source'] !== $newQuote['terms']['source']
            || $oldQuote['terms']['before'] !== $newQuote['terms']['before']
            || Arr::except($oldQuote['private'], 'proposed') !== Arr::except($newQuote['private'], 'proposed')) {
            throw AssistantFault::stale();
        }
        self::checkProposal($oldQuote['private']['proposed'], $newQuote['private']['proposed']);
    }

    /**
     * @param  array<string,mixed>  $previous
     * @param  array<string,mixed>  $proposed
     */
    private static function checkProposal(array $previous, array $proposed): void
    {
        if ($proposed['terms']['form']['warehouse'] === null
            && $previous['terms']['warehouse']['id'] !== $proposed['terms']['warehouse']['id']) {
            throw new InvalidArgumentException;
        }
        PurchaseDraftMatch::checkSelections($previous, $proposed);
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{id:string,number:null}
     */
    public function save(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        if (($quote['action'] ?? null) !== self::ACTION || ! is_string($quote['terms']['source']['operation_ref'] ?? null)
            || ! is_array($quote['terms']['after']['form'] ?? null)) {
            throw new InvalidArgumentException;
        }
        // RecordApproval already re-resolved the complete source and proposal
        // under these locks. Consume that exact quote, then let the ordinary
        // action recheck permission, mutability and the expected draft revision.
        $approval->consume($who, $quote, $key);
        $private = $quote['private'];
        $purchase = Purchase::where('company_id', $who->company->id)->where('created_by', $who->actor->id)
            ->whereKey($private['target_id'])->lockForUpdate()->first();
        if (! $purchase || $purchase->public_id !== $quote['terms']['source']['id']) {
            throw AssistantFault::stale();
        }
        $saved = app(UpdatePurchaseDraftAction::class)->execute(
            $purchase, $who->actor, $private['proposed']['private']['data'], $private['draft_revision'],
        );
        if ($saved->id !== $purchase->id || $saved->public_id !== $purchase->public_id || $saved->purchase_number !== null) {
            throw new InvalidArgumentException;
        }

        return ['id' => $saved->public_id, 'number' => null];
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array<mixed>
     */
    public static function receiptEvidence(array $quote): array
    {
        return PurchaseDrafts::receiptEvidence($quote['private']['proposed']);
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     * @return array<string,mixed>
     */
    private static function after(array $terms, array $record): array
    {
        $source = $terms['source'] ?? null;
        if (! is_array($source) || ! is_string($source['operation_ref'] ?? null)
            || ! preg_match(self::UUID_V4, $source['operation_ref'])
            || ! is_string($record['id'] ?? null) || ($source['id'] ?? null) !== $record['id']
            || ! array_key_exists('number', $source) || $source['number'] !== null || ! is_array($terms['after'] ?? null)) {
            throw new InvalidArgumentException;
        }

        return $terms['after'];
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     * @param  array<mixed>  $evidence
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, array $evidence): string
    {
        if ($action !== self::ACTION || app(SupportViewContext::class)->active()) {
            throw new AuthorizationException;
        }

        $status = $this->drafts->lifecycle($who, self::DRAFT, self::after($terms, $record), $record, $evidence);
        if ($status === 'removed') {
            throw new AuthorizationException;
        }

        return $status;
    }
}
