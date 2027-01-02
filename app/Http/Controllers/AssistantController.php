<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\AI\Insights\StaffReports;
use App\Application\AI\Insights\StatementSharing;
use App\Application\AI\Insights\TradeStatements;
use App\Application\AI\Operations\AssistantCommands;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantWire;
use App\Application\AI\Operations\SaleReceipt;
use App\Application\AI\Profiles\CustomerAliases;
use App\Application\AI\Profiles\ProfileCommands;
use App\Application\AI\Records\RecordProfile;
use App\Application\AI\Records\RecordWorkflows;
use App\Application\AI\Workflows\CashWorkflows;
use App\Http\Middleware\AssistantBoundary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AssistantController
{
    public function __invoke(Request $request, AssistantCommands $commands): JsonResponse
    {
        $identity = AssistantIdentity::http($request);
        $action = (string) $request->route('assistantAction');
        $lifecycle = 'X-Assistant-Receipt-Lifecycle';
        $extended = $request->headers->has($lifecycle);
        $lifecycleVersion = str_starts_with($action, 'purchases/') ? '2' : '1';
        if ($extended && ($request->headers->all($lifecycle) !== [$lifecycleVersion]
            || ! preg_match('~^(records|drafts|posting|receiving|purchases)/(status|confirm|cancel)$~D', $action))) {
            throw new AssistantFault;
        }
        $handoff = 'X-Assistant-Sale-Handoff';
        if (($request->headers->has($handoff) || $action === 'sale-handoff')
            && (! in_array($action, ['capabilities', 'sale-handoff'], true) || $request->headers->all($handoff) !== ['1'])) {
            throw new AssistantFault;
        }
        $history = 'X-Assistant-Customer-History';
        if ($request->headers->has($history) && (! in_array($action, ['profiles/capabilities', 'profiles/ask'], true)
            || $request->headers->all($history) !== ['1'])) {
            throw new AssistantFault;
        }
        $choices = $request->headers->has('X-Assistant-Balance-Choices');
        $selection = $request->headers->all('X-Assistant-Balance-Choice');
        if (($choices && (! in_array($action, ['profiles/capabilities', 'profiles/ask'], true)
            || $request->headers->all('X-Assistant-Balance-Choices') !== ['1']))
            || ($selection && (! $choices || $action !== 'profiles/ask' || count($selection) !== 1
                || ! preg_match('/^[0-9]{10}[a-f0-9]{64}$/D', $selection[0])))) {
            throw new AssistantFault;
        }
        if ($request->headers->has('X-Assistant-Follow-Up') && ! in_array($action, ['profiles/capabilities', 'profiles/ask'], true)) {
            throw new AssistantFault;
        }
        if ($request->headers->has('X-Assistant-Aliases') && ($action !== 'profiles/capabilities' || $request->headers->all('X-Assistant-Aliases') !== ['1'])) {
            throw new AssistantFault;
        }
        $data = $action === 'media/transfer' ? [] : AssistantWire::parse($action, AssistantBoundary::message($request));

        $reselect = 'X-Assistant-Sale-Reselect';
        $offered = $request->headers->has($reselect);
        $masked = array_key_exists('reselect_lines', $data);
        if (($offered && ($request->headers->all($reselect) !== ['1']
            || (! $masked && ! in_array($action, ['records/capabilities', 'drafts/capabilities'], true))))
            || ($masked && ! $offered)) {
            throw new AssistantFault;
        }

        if (str_starts_with($action, 'aliases/')) {
            return response()->json(app(CustomerAliases::class)->handle($identity, substr($action, 8), $data));
        }
        if (RecordProfile::tryFrom(explode('/', $action, 2)[0]) !== null) {
            $card = app(RecordWorkflows::class)->handle($identity, explode('/', $action, 2)[1], $data, $recordStatus);
            $response = response()->json($card)->header('X-Assistant-Shop-Date', now($identity->company->timezone)->toDateString());
            if ($offered) {
                $response->headers->set($reselect, '1');
            }
            if ($card['kind'] === 'record_result' && $recordStatus !== null) {
                if ($recordStatus === 'removed' || ($recordStatus === 'void' && ! str_starts_with($action, 'returns/'))) {
                    if (! $extended) {
                        throw AssistantFault::unavailable();
                    }
                    $response->headers->set($lifecycle, $lifecycleVersion);
                }
                $response->headers->set('X-Assistant-Record-Status', $recordStatus);
            }

            return $response;
        }
        if (str_starts_with($action, 'workflows/')) {
            $card = app(CashWorkflows::class)->handle($identity, substr($action, 10), $data, $documentStatus);
            $response = response()->json($card)->header('X-Assistant-Shop-Date', now($identity->company->timezone)->toDateString());
            // Preserve the original committed receipt exactly. A later reversal is a separate business event.
            if ($card['kind'] === 'work_receipt' && $documentStatus !== null) {
                $response->headers->set('X-Assistant-Document-Status', $documentStatus);
            }

            return $response;
        }
        if (str_starts_with($action, 'sharing/') || str_starts_with($action, 'statements/') || str_starts_with($action, 'staff_reports/')) {
            [$profile, $verb] = explode('/', $action, 2);
            $statements = match ($profile) {
                'sharing' => app(StatementSharing::class),
                'staff_reports' => app(StaffReports::class),
                default => app(TradeStatements::class),
            };
            $card = $statements->handle($identity, $verb, $data);

            return response()->json($card)->header('X-Assistant-Shop-Date', now($identity->company->timezone)->toDateString());
        }
        if (str_starts_with($action, 'profiles/')) {
            $aliases = null;
            $advertiseFollowUp = false;
            $advertiseChoices = false;
            $card = app(ProfileCommands::class)->handle($identity, substr($action, 9), $data, $request, $advertiseFollowUp, $aliases, $advertiseChoices);
            $response = $this->answerResponse($request, $card);
            if ($request->attributes->get('assistant_history_available') === true) {
                $response->headers->set($history, '1');
            }
            if ($advertiseChoices) {
                $response->headers->set('X-Assistant-Balance-Choices', '1');
            }
            if ($aliases !== null) {
                $response->headers->set('X-Assistant-Aliases', $aliases);
            }
            if ($advertiseFollowUp) {
                $response->headers->set('X-Assistant-Follow-Up', '1');
            }

            return $response;
        }

        $card = $action === 'sale-handoff'
            ? app(RecordWorkflows::class)->handoff($identity, $data)
            : $commands->handle($identity, $action, $data, $request);
        $response = $this->answerResponse($request, $card);
        if ($action === 'capabilities' && $request->attributes->get('sale_handoff_available') === true) {
            $response->headers->set($handoff, '1');
        }
        if ($action === 'sale-handoff' && $card['kind'] === 'record_review') {
            $response->headers->set('X-Assistant-Shop-Date', now($identity->company->timezone)->toDateString());
        }
        if (($card['kind'] ?? null) === 'receipt') {
            $response->headers->set('X-Assistant-Document-Status', app(SaleReceipt::class)->paymentStatus($identity, $card));
        }

        return $response;
    }

    /** @param array<string,mixed> $card */
    private function answerResponse(Request $request, array $card): JsonResponse
    {
        $response = response()->json($card);
        if (($card['kind'] ?? null) === 'answer' && ($card['metric'] ?? null) === 'record.balance') {
            $party = $request->attributes->get('assistant_balance_party');
            if (! is_array($party) || ($party[0] ?? null) !== $card['record']['id']
                || ! in_array($party[1] ?? null, ['customer', 'vendor'], true)) {
                throw AssistantFault::unavailable();
            }
            $response->headers->set('X-Assistant-Balance-Role', $party[1]);
            $history = $request->attributes->get('assistant_customer_history');
            if (is_array($history) && $party[1] === 'customer' && $history['id'] === $party[0]) {
                $response->headers->set('X-Assistant-Customer-History', '1');
                $response->headers->set('X-Assistant-Shop-Date', $history['shop_date']);
                $response->headers->set('X-Assistant-Last-Payment', $history['date']);
                if ($history['code'] !== null) {
                    $response->headers->set('X-Assistant-Customer-Code', rawurlencode($history['code']));
                }
            }
        }

        return $response;
    }
}
