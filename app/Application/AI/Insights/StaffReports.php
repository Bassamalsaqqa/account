<?php

declare(strict_types=1);

namespace App\Application\AI\Insights;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantOperations;
use App\Application\AI\Records\ResolvesRecord;
use App\Application\Reporting\Presentation\ReportRegistry;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class StaffReports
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
        StatementPolicy::requireChannel($who, staff: true);

        return DB::transaction(function () use ($who, $verb, $input): array {
            $metrics = $this->policy->permitted($who, staff: true);
            $scope = StatementPolicy::scope($who, staff: true);
            if ($verb === 'capabilities') {
                return $scope + ['kind' => 'staff_report_capabilities', 'metrics' => $metrics];
            }
            if (! in_array($verb, ['search', 'read'], true) || ! in_array(StatementPolicy::STAFF_KEY, $metrics, true)
                || ($verb === 'read' && $input['metric'] !== StatementPolicy::STAFF_KEY)) {
                throw AssistantFault::denied();
            }
            if ($this->operations->claim($who, 'staff_reports/'.$verb, $input) !== null) {
                throw AssistantFault::conflict();
            }

            $result = $verb === 'search' ? $this->search($who, $input) : $this->read($who, $input);
            if (! in_array(StatementPolicy::STAFF_KEY, $this->policy->permitted($who, staff: true), true)
                || StatementPolicy::scope($who, staff: true) !== $scope) {
                throw AssistantFault::denied();
            }

            return $scope + $result;
        }, 3);
    }

    /** @return Builder<Employee> */
    private function employees(AssistantIdentity $who): Builder
    {
        return Employee::where('company_id', $who->company->id)->where('active', true)
            ->select(['id', 'public_id', 'code', 'name']);
    }

    /** @return array{id:string,code:string,label:string} */
    private function matchEmployee(AssistantIdentity $who, Employee $employee): array
    {
        self::requireId($employee->public_id);
        if (in_array($employee->public_id, [$who->company->public_id, $who->actor->public_id], true)
            || $employee->code === null || ! StatementPolicy::staffReference($employee->code, 32)
            || ! StatementPolicy::staffReference($employee->name, 255)) {
            throw new InvalidArgumentException;
        }

        return ['id' => $employee->public_id, 'code' => $employee->code, 'label' => $employee->name];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private function search(AssistantIdentity $who, array $input): array
    {
        $query = $input['query'];
        if (! StatementPolicy::staffReference($query, 64) || mb_strlen($query) < 2) {
            throw new InvalidArgumentException;
        }
        // Binary prefix comparison keeps %, _, backslashes and case literal regardless of shop collation.
        $employees = $this->employees($who)
            ->whereRaw('(LOCATE(BINARY ?, BINARY code) = 1 OR LOCATE(BINARY ?, BINARY name) = 1)', [$query, $query])
            ->orderByRaw('BINARY code')->orderBy('id')->limit(StatementPage::SIZE + 1)->sharedLock()->get();
        $matches = [];
        foreach ($employees->take(StatementPage::SIZE) as $employee) {
            $matches[] = $this->matchEmployee($who, $employee);
        }

        return ['kind' => 'staff_matches', 'request_key' => $input['request_key'], 'query' => $query,
            'matches' => $matches, 'more' => $employees->count() > StatementPage::SIZE];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private function read(AssistantIdentity $who, array $input): array
    {
        $timezone = $who->company->timezone;
        if ($input['to'] > now($timezone)->toDateString() || ($input['page'] > 1 && $input['party_id'] === null)
            || ! StatementPolicy::staffReference($input['party_code'], 32)) {
            throw new InvalidArgumentException;
        }
        $employee = self::exact($this->employees($who), 'code', $input['party_code']);
        $selection = $this->matchEmployee($who, $employee);
        if ($input['party_id'] !== null && $selection['id'] !== $input['party_id']) {
            throw new InvalidArgumentException;
        }

        $report = $this->registry->execute($who->company, StatementPolicy::STAFF_KEY, [
            'employee_id' => $employee->id, 'currency_code' => $input['currency'], 'from' => $input['from'],
            'to' => $input['to'], 'page' => $input['page'], 'per_page' => StatementPage::SIZE,
        ]);
        $page = StaffStatementPage::project($report, $input, $employee->id, $timezone);
        $current = self::exact($this->employees($who), 'code', $input['party_code']);
        if ($current->id !== $employee->id || $this->matchEmployee($who, $current) !== $selection) {
            throw new InvalidArgumentException;
        }

        return ['kind' => 'staff_statement', 'party' => Arr::only($selection, ['id', 'label'])]
            + Arr::only($input, ['request_key', 'metric', 'party_code', 'currency', 'page', 'from', 'to']) + $page;
    }
}
