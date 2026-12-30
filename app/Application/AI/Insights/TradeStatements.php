<?php

declare(strict_types=1);

namespace App\Application\AI\Insights;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantOperations;
use App\Application\AI\Records\ResolvesRecord;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\Reporting\Presentation\ReportRegistry;
use App\Models\Customer;
use App\Models\Vendor;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Private first-party reports. No model, conversation history or delivery to another channel. */
final readonly class TradeStatements
{
    use ResolvesRecord;

    public function __construct(
        private ReportRegistry $registry,
        private StatementPolicy $policy,
        private AssistantOperations $operations,
    ) {}

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function handle(AssistantIdentity $who, string $verb, array $input): array
    {
        StatementPolicy::requireChannel($who);

        return DB::transaction(function () use ($who, $verb, $input): array {
            $metrics = $this->policy->permitted($who);
            $scope = StatementPolicy::scope($who);
            if ($verb === 'capabilities') {
                return $scope + ['kind' => 'statement_capabilities', 'metrics' => $metrics];
            }

            if ($verb !== 'read' || ! in_array($input['metric'], $metrics, true)) {
                throw AssistantFault::denied();
            }
            $timezone = $who->company->timezone;
            if ($input['to'] > now($timezone)->toDateString()) {
                throw new InvalidArgumentException;
            }
            $this->operations->claim($who, 'statements/read', $input);
            $customer = $input['metric'] === 'customers.statement';
            $party = $customer
                ? self::exact(Customer::where('company_id', $who->company->id), 'code', $input['party_code'])
                : self::exact(Vendor::where('company_id', $who->company->id), 'code', $input['party_code']);
            self::requireId($party->public_id);
            if ($party->status !== 'active' || ($input['party_id'] !== null && $party->public_id !== $input['party_id'])
                || in_array($party->public_id, [$who->company->public_id, $who->actor->public_id], true)) {
                throw new InvalidArgumentException;
            }

            $side = $customer ? 'customer_id' : 'vendor_id';
            $result = $this->registry->execute($who->company, $input['metric'], [
                $side => $party->id, 'currency_code' => $input['currency'], 'from' => $input['from'],
                'to' => $input['to'], 'page' => $input['page'], 'per_page' => StatementPage::SIZE,
            ]);
            $page = StatementPage::project($result, $input, $side, $party->id, $timezone);
            // The party and company rows remain locked. Recheck time-sensitive authority after the report.
            if (! in_array($input['metric'], $this->policy->permitted($who), true)) {
                throw AssistantFault::denied();
            }

            return $scope + ['kind' => 'statement', 'party' => SaleCandidates::named($party, app()->getLocale())]
                + Arr::only($input, ['request_key', 'metric', 'party_code', 'currency', 'page', 'from', 'to']) + $page;
        }, 3);
    }
}
