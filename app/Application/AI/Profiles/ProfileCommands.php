<?php

declare(strict_types=1);

namespace App\Application\AI\Profiles;

use App\Application\AI\Insights\AssistantInsights;
use App\Application\AI\Insights\CataloguePrice;
use App\Application\AI\Media\AssistantMedia;
use App\Application\AI\Media\ReviewedMedia;
use App\Application\AI\Operations\AssistantCommands;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantOperations;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\AI\Platform\AssistantStopped;
use App\Application\AI\Reads\AssistantReads;
use App\Application\AI\Reads\BalanceChoices;
use App\Application\AI\Reads\BalanceQuestion;
use App\Models\AiCompanyPolicy;
use App\Support\Assistant\WorkspaceContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final readonly class ProfileCommands
{
    public const ACTIONS = ['capabilities', 'workspace', 'ask', 'forget', 'consent', 'handoff', 'resume', 'media/review', 'media/accept'];

    public const VERSION = ['protocol_version' => 1, 'profile_version' => 1];

    public static function acceptsPrices(Request $request): bool
    {
        return config('assistant_platform.catalogue_prices_enabled') === true
            && $request->headers->all('X-Assistant-Catalogue-Price') === ['1'];
    }

    public function __construct(private AssistantOperations $operations, private AssistantCommands $commands,
        private Preferences $preferences, private Handoff $handoff) {}

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function handle(AssistantIdentity $who, string $verb, array $input, Request $request, bool &$advertiseFollowUp = false, ?string &$aliases = null, bool &$advertiseChoices = false): array
    {
        $advertiseChoices = false;
        $history = $request->headers->has('X-Assistant-Customer-History');
        $choices = $request->headers->has('X-Assistant-Balance-Choices');
        $aliases = null;
        $advertiseFollowUp = false;
        $followUp = $request->headers->has('X-Assistant-Follow-Up');
        if (($choices || $history) && (! in_array($who->channel, ['web', 'native'], true)
            || ($verb === 'ask' && ($followUp || array_key_exists('context_ref', $input) || array_key_exists('operation_ref', $input))))) {
            throw new AssistantFault;
        }
        if ($followUp && (! in_array($who->channel, ['web', 'native'], true) || $request->headers->all('X-Assistant-Follow-Up') !== ['1'] || ! in_array($verb, ['ask', 'capabilities'], true)
            || array_key_exists('context_ref', $input) || array_key_exists('operation_ref', $input))) {
            throw new AssistantFault;
        }
        $work = ! in_array($verb, ['capabilities', 'forget'], true) && ! ($verb === 'consent' && $input['allowed'] === false);
        if ($work && config('assistant_platform.profiles_enabled') !== true) {
            throw new AssistantFault(404, 'NOT_FOUND');
        }
        if ($verb === 'media/review') {
            DB::transaction(function () use ($who, $input) {
                $who->lock(true);
                $this->operations->claim($who, 'profiles/media/review', $input);
            });

            // Encrypted, single-use evidence owns duplicate detection across provider calls.
            return app(ReviewedMedia::class)->review($who, $input);
        }

        return DB::transaction(function () use ($who, $verb, $input, $request, $work, $followUp, &$advertiseFollowUp, &$aliases, $choices, $history, &$advertiseChoices) {
            $permissions = $who->lock($work);
            if ($verb === 'capabilities') {
                $card = $this->capabilities($who, $permissions, WorkspaceContext::linkedReview($request) !== null, self::acceptsPrices($request));
                if ($history && in_array('ask', $card['actions'], true)
                    && app(AssistantReads::class)->historyAvailable($who->company, $who->actor)) {
                    $request->attributes->set('assistant_history_available', true);
                }
                $advertiseChoices = $choices && in_array('ask', $card['actions'], true)
                    && app(AssistantReads::class)->available($who->company, $who->actor);
                $advertiseFollowUp = $followUp && in_array('sales.summary', $card['metrics'], true) && $this->allowsFollowUp($who);

                if ($request->headers->all('X-Assistant-Aliases') === ['1']) {
                    $aliases = app(CustomerAliases::class)->capability($who);
                }

                return $card;
            }
            if ($followUp) {
                return $this->followUp($who, $input);
            }

            if (($choices || $history) && $verb === 'ask') {
                $selection = $request->header('X-Assistant-Balance-Choice');
                $compound = $history ? BalanceQuestion::customerHistory($input['text']) : null;
                $question = $compound ?? ($choices ? BalanceQuestion::parse($input['text']) : null);
                if ($question?->type !== null && $question->name !== null) {
                    $this->operations->claim($who, $compound ? 'profiles/ask/history' : 'profiles/ask/balance', $input + ['selection' => $selection]);
                    $mode = $choices ? new BalanceChoices($who->authority($permissions), $selection) : null;

                    return app(AssistantReads::class)->answer($who->company, $who->actor, $input['text'], choices: $mode, request: $request, history: $compound !== null)
                        ?? throw AssistantFault::denied();
                }
                if ($selection !== null) {
                    throw AssistantFault::denied();
                }
            }

            // A disabled profile can erase remaining private context or replay
            // the exact erasure. It cannot allocate unbounded empty requests.
            $allowNew = $verb !== 'forget' || $this->canForget($who, $this->active($who, $permissions), WorkspaceContext::linkedReview($request) !== null);
            $prior = $verb === 'workspace' ? null : $this->operations->claim($who, 'profiles/'.$verb, $input, $allowNew);
            if ($verb === 'consent') {
                $entry = $this->preferences->change($who, $input, $prior !== null);
                if (! $prior && ! $input['allowed']) {
                    if ($input['purpose'] === 'memory') {
                        $this->handoff->discard($who);
                    } elseif (in_array($input['purpose'], ['audio', 'vision'], true)) {
                        app(AssistantMedia::class)->forgetOwned($who, $input['purpose']);
                    }
                }

                return self::VERSION + ['kind' => 'consent'] + $entry;
            }
            if ($verb === 'forget') {
                if (! $prior) {
                    $this->handoff->discard($who);
                    app(AssistantMedia::class)->forgetOwned($who);
                    CustomerAliases::discard($who);
                    WorkspaceContext::forget($request);
                }

                return self::VERSION + ['kind' => 'forgotten'];
            }
            if ($prior?->operation_ref) {
                return $this->commands->replay($who, $prior, $permissions);
            }
            if ($verb === 'ask' || $verb === 'media/accept') {
                $text = match (true) {
                    $verb === 'ask' => $input['text'],
                    $prior !== null => app(AssistantMedia::class)->repeatRead($who, $input['operation_ref'], $input['request_key']),
                    default => app(ReviewedMedia::class)->accept($who, $input),
                };
                $card = $this->commands->propose($who, $permissions, $request, $text, $input['context_ref'] ?? null,
                    $input['operation_ref'] ?? null, $verb === 'ask', $prior !== null);
            } else {
                $who->requireSale($permissions);
                $only = WorkspaceContext::linkedReview($request);
                if (! $this->preferences->remembers($who) && (! $only || ($verb !== 'workspace' && $input['operation_ref'] !== $only))) {
                    throw AssistantFault::denied();
                }
                if ($verb === 'workspace') {
                    return self::VERSION + $who->labels() + ['kind' => 'workspace', 'pending' => $this->handoff->workspace($who, $only)];
                }
                if ($verb === 'handoff') {
                    return self::VERSION + $this->handoff->issue($who, $input, $prior !== null);
                }
                if ($verb !== 'resume') {
                    throw AssistantFault::denied();
                }
                $card = $this->handoff->resume($who, $input, $who->authority($permissions));
                if ($only && $only === $card['operation_ref']) {
                    $request->session()->forget('assistant_linked_review');
                }
            }
            if (isset($card['operation_ref'])) {
                $this->operations->attach($who, $input['request_key'], $card);
            } elseif ($verb === 'media/accept' && ! $prior) {
                app(AssistantMedia::class)->rememberRead($who, $input['operation_ref'], $input['request_key'], $input['text']);
            }

            return $card;
        }, 3);
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private function followUp(AssistantIdentity $who, array $input): array
    {
        if (! $this->allowsFollowUp($who)) {
            throw AssistantFault::denied();
        }

        // Bind the header to the request key. Even a retry must run a fresh report.
        $prior = $this->operations->claim($who, 'profiles/ask/follow-up', $input);
        if ($prior?->operation_ref !== null) {
            throw AssistantFault::conflict();
        }
        $text = $input['text'];
        // Accept only the two complete read questions generated by the workspace.
        $currency = '(?:ILS|USD|JOD|EUR)';
        if (! preg_match('/\A(?:Sales last month(?: in '.$currency.')? after returns|كم بعنا الشهر الماضي(?: '.$currency.')? بعد المرتجعات؟)\z/u', $text)) {
            throw AssistantFault::denied();
        }
        $report = app(AssistantInsights::class)->answer($who->company, $who->actor, $text);
        if (($report['metric'] ?? null) !== 'sales.summary') {
            throw AssistantFault::denied();
        }

        return self::VERSION + $who->labels() + ['kind' => 'insight'] + $report;
    }

    private function allowsFollowUp(AssistantIdentity $who): bool
    {
        $policy = AiCompanyPolicy::where('company_id', $who->company->id)->lockForUpdate()->first();

        return $policy?->enabled && $policy->follow_up_enabled;
    }

    /** @param list<string> $permissions */
    private function active(AssistantIdentity $who, array $permissions): bool
    {
        if (config('assistant_platform.profiles_enabled') !== true || ! in_array('ai.assistant.use', $permissions, true)) {
            return false;
        }
        try {
            app(AssistantAccess::class)->requireAvailable($who->company, $who->actor, $who->channel, true);

            return true;
        } catch (AssistantStopped) {
            return false;
        }
    }

    private function canForget(AssistantIdentity $who, bool $active, bool $linked): bool
    {
        return $active || $linked || $this->preferences->hasContext($who->company, $who->actor);
    }

    /** @param list<string> $permissions
     * @return array<string,mixed> */
    private function capabilities(AssistantIdentity $who, array $permissions, bool $linked, bool $prices): array
    {
        $active = $this->active($who, $permissions);
        ['consent' => $consent, 'media' => $media] = $this->preferences->capabilities($who, $active);
        $actions = $active || $consent ? ['consent'] : [];
        if ($this->canForget($who, $active, $linked)) {
            $actions[] = 'forget';
        }
        if (! $actions) {
            throw new AssistantFault(404, 'NOT_FOUND');
        }
        $metrics = [];
        if ($active) {
            $metrics = app(AssistantInsights::class)->available($who->company, $who->actor);
            if ($prices && app(CataloguePrice::class)->available($who->company, $who->actor)) {
                $metrics[] = 'catalogue.sale-price';
            }
            $sell = $who->maySell($permissions);
            if ($sell || $metrics || app(AssistantReads::class)->available($who->company, $who->actor)) {
                $actions[] = 'ask';
            }
            if ($sell && ($linked || $this->preferences->remembers($who))) {
                array_push($actions, 'workspace', 'handoff', 'resume');
            }
            if ($media) {
                $actions[] = 'media/review';
                if (in_array('audio', $media, true)) {
                    $actions[] = 'media/accept';
                }
            }
        }

        return self::VERSION + $who->labels() + ['kind' => 'profiles'] + compact('actions', 'metrics', 'media', 'consent');
    }
}
