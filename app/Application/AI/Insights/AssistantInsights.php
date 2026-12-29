<?php

declare(strict_types=1);

namespace App\Application\AI\Insights;

use App\Application\AI\AssistantInvoiceAnswer;
use App\Application\AI\AssistantRecordContext;
use App\Application\AI\AssistantReportCatalog;
use App\Application\AI\AssistantReportEntityResolver;
use App\Application\AI\AssistantReportExecutor;
use App\Application\AI\AssistantUnavailable;
use App\Application\Reporting\Presentation\ReportRegistry;
use App\Application\Reporting\Security\ReportingGuard;
use App\Exceptions\NoActiveCompanyException;
use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/** The channel owns admission and the authority transaction. Every read is freshly authorized. */
final readonly class AssistantInsights
{
    public function __construct(
        private AssistantReportCatalog $catalog,
        private ReportingGuard $guard,
        private InsightQuestion $question,
        private AssistantReportExecutor $executor,
        private InsightPresenter $presenter,
    ) {}

    /** @return list<string> */
    public function available(Company $company, User $actor): array
    {
        return $this->catalog->permittedKeys($company, $actor);
    }

    /**
     * @param  array<string,mixed>|null  $context
     * @return array{metric:string,title:string,as_of:string,rows:list<array{label:string,value:string,currency:?string}>}|null
     */
    public function answer(Company $company, User $actor, string $text, ?array $context = null): ?array
    {
        $permissions = $context === null ? null : $this->permissions($company, $actor);
        $record = $context === null ? null : $this->record($company, $actor, $context);
        $invoice = $record?->isExactInvoiceQuestion($text);
        $month = $this->question->salesMonthToDate($text);
        if ($month !== null) {
            $company = $this->guard->company($company, $actor);
            $today = now($company->timezone);
            if ($today->month !== $month) {
                throw new AssistantUnavailable('question_invalid');
            }
            $text = 'Sales from '.$today->format('Y-m-01').' to '.$today->toDateString();
        }
        $plan = $invoice ? null : $this->question->plan($company, $text, $record);
        if (! $invoice && $plan === null) {
            return null;
        }

        $key = $plan->reportKey ?? 'sales.last-invoice';
        $permissions ??= $this->permissions($company, $actor);
        $this->catalog->authorize($company, $actor, $key);
        $company = $month !== null ? $company : $this->guard->company($company, $actor);
        $restrictions = [];
        if ($plan === null) {
            $report = app(AssistantInvoiceAnswer::class)->answer($company, $actor, $record->publicId);
        } else {
            foreach (['customer_name' => 'customers.view', 'vendor_name' => 'vendors.view',
                'product_name' => 'inventory.stock.view', 'warehouse_name' => 'inventory.stock.view'] as $field => $grant) {
                if (isset($plan->filters[$field]) && ! in_array($grant, $permissions, true)) {
                    throw new AuthorizationException;
                }
            }
            AssistantReportEntityResolver::assertMentionedEntities($company, $actor, $text, [['filters' => $plan->filters]]);
            $restrictions = $this->question->restrictions($plan, $text);
            if ($restrictions === []) {
                $report = $this->executor->execute($company, $actor, $plan);
            } else {
                // Account class and stock status are canonical registry filters only.
                // Apply them before pagination and aggregation, never to a page of results.
                $filters = AssistantReportEntityResolver::resolve($company, $actor, $plan) + $restrictions;
                $result = app(ReportRegistry::class)->execute($company, $key, $filters);
                $report = $this->executor->project($company, $actor, $plan, $result, $filters);
            }
        }

        $answer = $this->presenter->present($report, $restrictions);
        $record?->revalidate($company, $actor);
        $this->catalog->authorize($company, $actor, $key);
        if ($permissions !== $this->permissions($company, $actor)) {
            throw new AuthorizationException;
        }

        return $answer;
    }

    /** @return list<string> */
    private function permissions(Company $company, User $actor): array
    {
        try {
            return $this->guard->readPermissions($company, $actor, 'ai.assistant.use');
        } catch (NoActiveCompanyException) {
            throw new AuthorizationException;
        }
    }

    /** @param array<string,mixed> $context */
    private function record(Company $company, User $actor, array $context): AssistantRecordContext
    {
        if (count($context) !== 2 || ! is_string($context['type'] ?? null)
            || ! is_string($context['public_id'] ?? null)
            || ! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $context['public_id'])) {
            throw new AssistantUnavailable('proposal_stale');
        }

        return AssistantRecordContext::resolve($company, $actor, $context['type'], $context['public_id']);
    }
}
