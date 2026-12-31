<?php

declare(strict_types=1);

namespace App\Application\AI\Operations;

use App\Application\AI\AssistantRecordContext;
use App\Application\AI\Insights\AssistantInsights;
use App\Application\AI\Insights\CataloguePrice;
use App\Application\AI\Media\AssistantMedia;
use App\Application\AI\Media\InvoiceDocument;
use App\Application\AI\Messaging\CashMessages;
use App\Application\AI\Messaging\SaleMessages;
use App\Application\AI\Profiles\ProfileCommands;
use App\Application\AI\Reads\AssistantReads;
use App\Application\AI\Records\RecordWorkflows;
use App\Application\AI\Sales\SaleQuote;
use App\Models\Company;
use App\Models\User;
use App\Support\Assistant\WorkspaceContext;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class AssistantCommands
{
    public function __construct(private AssistantOperations $operations, private SaleQuote $quotes,
        private AssistantReads $reads, private AssistantMedia $media) {}

    /** @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function fromMessage(Company $company, User $actor, string $binding, string $action, array $data, ?int $claimedEvent = null): array
    {
        if (! in_array($action, ['turn', 'revise', 'cancel', 'cash', 'sale'], true) || DB::transactionLevel() !== 0) {
            throw AssistantFault::denied();
        }
        $context = app(CompanyContext::class);
        $saved = clone $context;
        $guard = auth()->guard();
        $prior = $guard->hasUser() ? $guard->user() : null;
        if ($prior && (int) $prior->getAuthIdentifier() !== $actor->id) {
            throw AssistantFault::denied();
        }
        try {
            $guard->setUser($actor);
            $context->setCompany($company, $actor);
            $who = AssistantIdentity::sender($company, $actor, $binding);

            if (in_array($action, ['cash', 'sale'], true)) {
                if (array_keys($data) !== ['inbox_id'] || ! is_int($data['inbox_id'])) {
                    throw AssistantFault::denied();
                }
                $messages = $action === 'cash' ? app(CashMessages::class) : app(SaleMessages::class);
                $messages->process($who, $data['inbox_id']);

                return [];
            }

            return $this->handle($who, $action, AssistantWire::parse($action, json_encode($data, JSON_THROW_ON_ERROR)), claimedEvent: $claimedEvent);
        } finally {
            $context->restoreSessionless($saved);
            if ($prior) {
                $guard->setUser($prior);
            } else {
                $guard->forgetUser();
            }
        }
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function handle(AssistantIdentity $who, string $action, array $input, ?Request $request = null, ?int $claimedEvent = null): array
    {
        if ($action === 'confirm') {
            return SaleConfirmation::execute($who, $input);
        }
        if ($who->channel === 'messaging' && $action === 'status') {
            SaleMessages::consume($who, $action, $input);
        }
        // Decode and charge only after admission, with no provider work inside a transaction.
        $transcript = null;
        if (($input['input']['kind'] ?? null) === 'media' && config('assistant_platform.profiles_enabled') === true) {
            // Once review is negotiated, the legacy turn route cannot bypass a transcript correction.
            throw new AssistantFault(422, 'CANNOT_PREPARE');
        }
        if ($action === 'media/transfer' || ($input['input']['kind'] ?? null) === 'media') {
            DB::transaction(fn () => $who->lock(true));
            if ($action === 'media/transfer' && $request) {
                $result = $this->media->transfer($who->company, $who->actor, $who->channel, $who->binding, $request);
                DB::transaction(fn () => $who->lock(true));

                return $result;
            }
            $existing = DB::transaction(function () use ($who, $action, $input, $request) {
                $permissions = $who->lock(true);
                $prior = $this->operations->claim($who, $action, $input);
                if (! $prior) {
                    return null;
                }
                if (! $prior->operation_ref) {
                    $operation = $input['input']['operation_ref'];
                    $text = $this->media->repeatRead($who, $operation, $input['request_key']);

                    return $this->propose($who, $permissions, $request, $text, $input['context_ref'] ?? null, $operation, false, true);
                }

                return $this->replay($who, $prior, $permissions);
            });
            if ($existing !== null) {
                return $existing;
            }
            $transcript = $this->media->consume($who->company, $who->actor, $who->channel, $who->binding, $input);
            if ($transcript instanceof InvoiceDocument) {
                // A document is evidence only. Never reinterpret its contents as user instructions.
                throw new AssistantFault(422, 'CANNOT_PREPARE');
            }
        }

        return DB::transaction(function () use ($who, $action, $input, $request, $transcript, $claimedEvent) {
            $permissions = $who->lock(! in_array($action, ['status', 'cancel'], true));
            if ($who->channel === 'messaging' && in_array($action, ['turn', 'revise', 'cancel'], true)
                && (! $claimedEvent || ! DB::table('assistant_message_inbox')->where('id', $claimedEvent)
                    ->where('binding', $who->binding)->where('state', 'claimed')->where('expires_at', '>', now())
                    ->lockForUpdate()->first())) {
                throw AssistantFault::stale();
            }
            if ($action === 'capabilities') {
                $actions = [];
                if ($who->maySell($permissions)) {
                    $actions[] = 'sale.cash.partial';
                    if ($request?->headers->all('X-Assistant-Sale-Handoff') === ['1']
                        && app(RecordWorkflows::class)->canHandoff($who, $permissions)) {
                        $request->attributes->set('sale_handoff_available', true);
                    }
                }
                if ($this->reads->available($who->company, $who->actor)) {
                    $actions[] = 'record.balance';
                }
                if (! $actions) {
                    throw AssistantFault::denied();
                }
                if ($this->media->available($who->company, $who->actor, $who->channel)) {
                    $actions[] = 'media.prepare';
                }

                return AssistantOperations::CARD + $who->labels() + ['actions' => $actions];
            }
            if ($action === 'status') {
                $who->requireSale($permissions, true);
                $row = $this->operations->load($who, $input['operation_ref']);

                return $this->operations->status($who, $row, $input);
            }
            $row = isset($input['operation_ref']) ? $this->operations->load($who, $input['operation_ref']) : null;
            $prior = $this->operations->claim($who, $action, $input);
            if ($row && $row->state === 'committed') {
                if ($action === 'revise') {
                    throw AssistantFault::conflict();
                }
                $who->requireSale($permissions, true);

                return app(SaleReceipt::class)->recover($who, $row);
            }
            if ($action === 'cancel' && $row) {
                return $this->cancel($row, $input);
            }

            if ($action === 'media/prepare') {
                return $this->media->prepare($who->company, $who->actor, $who->channel, $who->binding, $input);
            }
            $authority = $who->authority($permissions);
            if ($prior?->operation_ref) {
                return $this->replay($who, $prior, $permissions);
            }
            if ($action === 'turn') {
                $card = $this->propose($who, $permissions, $request, $transcript ?? $input['input']['text'],
                    $input['context_ref'] ?? null, $input['input']['operation_ref'] ?? null, false, $prior !== null && $transcript === null);
                if (isset($card['operation_ref'])) {
                    $this->operations->attach($who, $input['request_key'], $card);
                } elseif (is_string($transcript)) {
                    $this->media->rememberRead($who, $input['input']['operation_ref'], $input['request_key'], $transcript);
                }

                return $card;
            } elseif ($action === 'revise' && $row) {
                $who->requireSale($permissions);
                $refresh = $input['change']['kind'] === 'refresh';
                $this->operations->checkParent($row, $input, $refresh);
                if (! $refresh && $row->authority !== $authority) {
                    throw AssistantFault::stale();
                }
                $quote = $this->quotes->revise($who->company, $who->actor, $this->operations->unpack($row)['quote'], $input['change']);
            } else {
                throw new AssistantFault;
            }

            $card = $this->operations->save($who, $quote, $authority, $row, $input['input']['operation_ref'] ?? null);
            $this->operations->attach($who, $input['request_key'], $card);

            return $card;
        }, 3);
    }

    /**
     * A reviewed transcript and a typed turn enter the same read/proposal boundary.
     *
     * @param  list<string>  $permissions
     * @return array<string,mixed>
     */
    public function propose(AssistantIdentity $who, array $permissions, ?Request $request, string $text, ?string $ref,
        ?string $operation, bool $insights, bool $readReplay): array
    {
        $context = null;
        if ($ref !== null) {
            if ($who->channel !== 'web' || ! $request || ! ($context = WorkspaceContext::find($request, $ref))) {
                throw AssistantFault::denied();
            }
            AssistantRecordContext::resolve($who->company, $who->actor, $context['type'], $context['public_id']);
        }
        $answer = $this->reads->answer($who->company, $who->actor, $text, $context, request: $request);
        if ($answer !== null) {
            return $answer;
        }
        if ($insights) {
            $report = app(AssistantInsights::class)->answer($who->company, $who->actor, $text, $context);
            if ($report !== null) {
                return ProfileCommands::VERSION + $who->labels() + ['kind' => 'insight'] + $report;
            }
        }
        if (CataloguePrice::recognizes($text)) {
            if (! $insights || $context !== null || ! $request || ! ProfileCommands::acceptsPrices($request)) {
                throw AssistantFault::denied();
            }
            $price = app(CataloguePrice::class)->answer($who->company, $who->actor, $text) ?? throw AssistantFault::denied();

            return ProfileCommands::VERSION + $who->labels() + ['kind' => 'insight'] + $price;
        }
        if ($readReplay) {
            throw AssistantFault::conflict();
        }
        $who->requireSale($permissions);
        $quote = $this->quotes->start($who->company, $who->actor, $text);

        return $this->operations->save($who, $quote, $who->authority($permissions), null, $operation);
    }

    /** @param list<string> $permissions
     * @return array<string,mixed>
     */
    public function replay(AssistantIdentity $who, stdClass $prior, array $permissions): array
    {
        $who->requireSale($permissions);
        $previous = $this->operations->load($who, $prior->operation_ref);
        if ($previous->revision !== $prior->revision || $previous->authority !== $who->authority($permissions)
            || $previous->expires_at <= now('UTC')->toDateTimeString()) {
            throw AssistantFault::stale();
        }

        return $this->operations->unpack($previous)['card'];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function cancel(stdClass $row, array $input): array
    {
        $this->operations->checkParent($row, $input, true);
        if (! in_array($row->state, ['needs_choice', 'awaiting_confirmation', 'cancelled'], true)) {
            throw AssistantFault::conflict();
        }
        DB::table('assistant_operations')->where('operation_ref', $row->operation_ref)
            ->update(['state' => 'cancelled', 'sealed_review' => null, 'updated_at' => now()]);

        return AssistantOperations::CARD + ['kind' => 'status', 'state' => 'cancelled'] + Arr::only($input, ['operation_ref', 'review_ref', 'revision']);
    }
}
