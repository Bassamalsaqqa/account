<?php

declare(strict_types=1);

namespace Tests\Feature\Phase7;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Expenses\PostExpenseAction;
use App\Models\Company;
use App\Models\Expense;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExpenseAttachmentDownloadTest extends Phase7TestCase
{
    private const string OPERATING_PAYLOAD = "%PDF-1.4\nSYNTHETIC-OPERATING-ATTACHMENT-BYTES\n%%EOF\n";

    private const string LANDED_PAYLOAD = "%PDF-1.4\nSYNTHETIC-LANDED-COST-ATTACHMENT-BYTES\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_authorized_actors_download_expected_operating_and_landed_cost_attachment_contents(): void
    {
        $operatingExpense = $this->createExpenseWithAttachment(
            Expense::CLASSIFICATION_OPERATING,
            'operating-receipt.pdf',
            self::OPERATING_PAYLOAD,
            'download-pos-op'
        );
        $landedExpense = $this->createExpenseWithAttachment(
            Expense::CLASSIFICATION_LANDED_COST,
            'landed-receipt.pdf',
            self::LANDED_PAYLOAD,
            'download-pos-landed'
        );

        $expenseReader = $this->customActor(['money.expense.view']);
        $this->activateForHttp($expenseReader, $this->company);

        $operatingResponse = $this->get(route('attachments.expenses.download', $operatingExpense->public_id));
        $operatingResponse->assertOk()
            ->assertDownload('operating-receipt.pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(self::OPERATING_PAYLOAD, $operatingResponse->streamedContent());

        $landedReader = $this->customActor(['money.expense.view', 'purchasing.cost.view']);
        $this->activateForHttp($landedReader, $this->company);

        $landedResponse = $this->get(route('attachments.expenses.download', $landedExpense->public_id));
        $landedResponse->assertOk()
            ->assertDownload('landed-receipt.pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(self::LANDED_PAYLOAD, $landedResponse->streamedContent());
    }

    public function test_unauthenticated_request_redirects_to_login_without_exposing_attachment(): void
    {
        $operatingExpense = $this->createExpenseWithAttachment(
            Expense::CLASSIFICATION_OPERATING,
            'operating-guest.pdf',
            self::OPERATING_PAYLOAD,
            'download-guest-op'
        );
        $landedExpense = $this->createExpenseWithAttachment(
            Expense::CLASSIFICATION_LANDED_COST,
            'landed-guest.pdf',
            self::LANDED_PAYLOAD,
            'download-guest-landed'
        );

        $this->clearAuthAndTenancy();

        $operatingResponse = $this->get(route('attachments.expenses.download', $operatingExpense->public_id));
        $operatingResponse->assertRedirect(route('login'));
        $this->assertDeniedResponseDoesNotExposeAttachment($operatingResponse, self::OPERATING_PAYLOAD, (string) $operatingExpense->attachment_path);

        $landedResponse = $this->get(route('attachments.expenses.download', $landedExpense->public_id));
        $landedResponse->assertRedirect(route('login'));
        $this->assertDeniedResponseDoesNotExposeAttachment($landedResponse, self::LANDED_PAYLOAD, (string) $landedExpense->attachment_path);
    }

    public function test_cross_company_actor_cannot_download_other_company_attachment(): void
    {
        $operatingExpense = $this->createExpenseWithAttachment(
            Expense::CLASSIFICATION_OPERATING,
            'operating-tenant-a.pdf',
            self::OPERATING_PAYLOAD,
            'download-cross-op'
        );
        $landedExpense = $this->createExpenseWithAttachment(
            Expense::CLASSIFICATION_LANDED_COST,
            'landed-tenant-a.pdf',
            self::LANDED_PAYLOAD,
            'download-cross-landed'
        );

        $this->clearAuthAndTenancy();

        $otherOwner = User::factory()->create(['locale' => 'ar']);
        $otherCompany = app(CreateCompanyAction::class)->execute($otherOwner, [
            'name_ar' => 'شركة أخرى',
            'name_en' => 'Other Company Co',
            'base_currency_code' => 'ILS',
        ]);

        $this->activateForHttp($otherOwner, $otherCompany);

        $operatingResponse = $this->get(route('attachments.expenses.download', $operatingExpense->public_id));
        $operatingResponse->assertNotFound();
        $this->assertDeniedResponseDoesNotExposeAttachment($operatingResponse, self::OPERATING_PAYLOAD, (string) $operatingExpense->attachment_path);

        $landedResponse = $this->get(route('attachments.expenses.download', $landedExpense->public_id));
        $landedResponse->assertNotFound();
        $this->assertDeniedResponseDoesNotExposeAttachment($landedResponse, self::LANDED_PAYLOAD, (string) $landedExpense->attachment_path);

        // Even a user belonging to both companies cannot download Company A's attachment while Company B is active.
        $otherCompany->users()->attach($this->owner->id, [
            'status' => 'active',
            'is_owner' => false,
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->activateForHttp($this->owner, $otherCompany);

        $multiCompanyResponse = $this->get(route('attachments.expenses.download', $operatingExpense->public_id));
        $multiCompanyResponse->assertNotFound();
        $this->assertDeniedResponseDoesNotExposeAttachment($multiCompanyResponse, self::OPERATING_PAYLOAD, (string) $operatingExpense->attachment_path);
    }

    public function test_actor_missing_money_expense_view_is_forbidden_without_exposing_attachment(): void
    {
        $operatingExpense = $this->createExpenseWithAttachment(
            Expense::CLASSIFICATION_OPERATING,
            'operating-no-perm.pdf',
            self::OPERATING_PAYLOAD,
            'download-no-view-op'
        );
        $landedExpense = $this->createExpenseWithAttachment(
            Expense::CLASSIFICATION_LANDED_COST,
            'landed-no-perm.pdf',
            self::LANDED_PAYLOAD,
            'download-no-view-landed'
        );

        $actorWithoutExpenseView = $this->customActor(['purchasing.cost.view', 'sales.invoice.view']);
        $this->activateForHttp($actorWithoutExpenseView, $this->company);

        $operatingResponse = $this->get(route('attachments.expenses.download', $operatingExpense->public_id));
        $operatingResponse->assertForbidden();
        $this->assertDeniedResponseDoesNotExposeAttachment($operatingResponse, self::OPERATING_PAYLOAD, (string) $operatingExpense->attachment_path);

        $landedResponse = $this->get(route('attachments.expenses.download', $landedExpense->public_id));
        $landedResponse->assertForbidden();
        $this->assertDeniedResponseDoesNotExposeAttachment($landedResponse, self::LANDED_PAYLOAD, (string) $landedExpense->attachment_path);
    }

    public function test_landed_cost_attachment_missing_purchasing_cost_view_is_forbidden_without_exposing_attachment(): void
    {
        $landedExpense = $this->createExpenseWithAttachment(
            Expense::CLASSIFICATION_LANDED_COST,
            'landed-cost-restricted.pdf',
            self::LANDED_PAYLOAD,
            'download-landed-no-cost-view'
        );

        $expenseOnlyActor = $this->customActor(['money.expense.view', 'money.expense.manage']);
        $this->activateForHttp($expenseOnlyActor, $this->company);

        $response = $this->get(route('attachments.expenses.download', $landedExpense->public_id));
        $response->assertForbidden();
        $this->assertDeniedResponseDoesNotExposeAttachment($response, self::LANDED_PAYLOAD, (string) $landedExpense->attachment_path);
    }

    private function createExpenseWithAttachment(
        string $classification,
        string $attachmentName,
        string $payload,
        string $idempotencyKey
    ): Expense {
        $this->activateForHttp($this->owner, $this->company);
        $category = $classification === Expense::CLASSIFICATION_LANDED_COST
            ? $this->landedCategory
            : $this->operatingCategory;
        $path = 'expenses/'.$this->company->id.'/'.$idempotencyKey.'.pdf';
        Storage::disk('local')->put($path, $payload);

        return app(PostExpenseAction::class)->execute($this->company, $this->owner, [
            'category_id' => $category->id,
            'expense_date' => '2026-10-02',
            'classification' => $classification,
            'description' => 'Attachment download test '.$idempotencyKey,
            'currency_code' => 'ILS',
            'amount' => '125.00',
            'exchange_rate' => '1.0000000000',
            'payment_method' => Expense::METHOD_CASH,
            'money_account_id' => $this->cashAccount->id,
            'attachment_path' => $path,
            'attachment_name' => $attachmentName,
            'attachment_mime' => 'application/pdf',
            'attachment_size' => strlen($payload),
            'idempotency_key' => $idempotencyKey,
        ]);
    }

    private function activateForHttp(User $actor, Company $company): void
    {
        session(['active_company_id' => $company->id]);
        app(CompanyContext::class)->setCompany($company, $actor);
        $this->actingAs($actor);
        setPermissionsTeamId($company->id);
        $actor->unsetRelation('roles')->unsetRelation('permissions');
    }

    private function clearAuthAndTenancy(): void
    {
        auth()->logout();
        $this->app['auth']->forgetGuards();
        session()->flush();
        app(CompanyContext::class)->clear();
    }

    private function assertDeniedResponseDoesNotExposeAttachment(
        TestResponse $response,
        string $protectedBytes,
        string $attachmentPath
    ): void {
        $base = $response->baseResponse;
        $this->assertNotInstanceOf(StreamedResponse::class, $base);
        $this->assertNotInstanceOf(BinaryFileResponse::class, $base);
        $response->assertHeaderMissing('Content-Disposition');

        $content = (string) $response->getContent();
        $this->assertStringNotContainsString($protectedBytes, $content);
        $this->assertStringNotContainsString($attachmentPath, $content);
    }
}
