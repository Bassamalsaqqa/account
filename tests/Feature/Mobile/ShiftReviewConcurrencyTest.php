<?php

declare(strict_types=1);

namespace Tests\Feature\Mobile;

use App\Actions\Company\CreateCompanyAction;
use App\Models\CompanyMobileSetting;
use App\Models\Currency;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\MobileShiftClosure;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Services\Tenancy\CompanyRoleService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\Support\StrictBarrier;
use Tests\TestCase;

final class ShiftReviewConcurrencyTest extends TestCase
{
    use EnforcesDisposableDatabaseOwnership;

    protected function tearDown(): void
    {
        try {
            $this->exitAndVerifyIsolatedDisposableSchema();
        } finally {
            parent::tearDown();
        }
    }

    #[TestWith([false, true], 'reviewed verification holds the lock')]
    #[TestWith([false, false], 'reviewed submission holds the lock')]
    #[TestWith([true, true], 'legacy verification holds the lock')]
    #[TestWith([true, false], 'undated legacy submission holds the lock')]
    public function test_delayed_original_and_verification_have_one_durable_outcome(bool $legacy, bool $verifyFirst): void
    {
        $this->enterIsolatedDisposableSchema();
        config(['mobile.enabled' => true, 'mobile.merchant_api_enabled' => true]);
        Currency::updateOrCreate(['code' => 'ILS'], ['name' => 'Shekel', 'symbol' => 'ILS', 'minor_units' => 2, 'active' => true]);
        $owner = User::factory()->create();
        // Avoid crossing the business date while the independent workers start.
        $zone = now('UTC')->hour === 23 ? 'Asia/Hebron' : 'UTC';
        $company = app(CreateCompanyAction::class)->execute($owner, [
            'name_ar' => 'متجر تجريبي', 'base_currency_code' => 'ILS', 'timezone' => $zone,
        ]);
        app(CompanyRoleService::class)->seedCompanyRoles($company);
        setPermissionsTeamId($company->id);
        $owner->assignRole('Owner');
        app(CompanyContext::class)->setCompany($company, $owner);
        $drawer = MoneyAccount::where('company_id', $company->id)->where('account_type', MoneyAccount::TYPE_CASH)
            ->where('currency_code', 'ILS')->firstOrFail();
        CompanyMobileSetting::updateOrCreate(['company_id' => $company->id], ['approved_cash_account_id' => $drawer->id]);
        $device = (string) Str::uuid();
        MobileDevice::create(['device_id' => $device, 'device_name' => 'Count test', 'user_id' => $owner->id]);
        $token = 'st_m_'.bin2hex(random_bytes(32));
        MobileAccessToken::create([
            'token_hash' => hash('sha256', $token), 'device_id' => $device, 'user_id' => $owner->id,
            'company_id' => $company->id, 'password_epoch' => $owner->refresh()->mobilePasswordEpoch(), 'expires_at' => now()->addHour(),
        ]);

        $uri = "/api/mobile/v1/companies/{$company->public_id}/reports/shift-close";
        $key = (string) Str::uuid();
        $headers = ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => $key, 'Content-Type' => 'application/json', 'Accept' => 'application/json'];
        $intent = [
            'cash_account_id' => $drawer->public_id, 'shift_date' => now($zone)->toDateString(),
            'reviewed_cash' => '17.25', 'currency' => 'ILS', 'currency_minor_units' => 2, 'notes' => 'جرد المساء',
        ];
        $original = $legacy
            ? ['counted_cash' => $intent['reviewed_cash'], 'cash_account_id' => $drawer->public_id, 'notes' => $intent['notes']]
            : ['shift_review' => 'submit_v1'] + $intent;
        $verify = ['shift_review' => $legacy ? 'verify_legacy_v1' : 'verify_v1'] + $intent;
        $before = $this->economicState();
        [$first, $second] = $this->race($uri, $headers, $verifyFirst ? $verify : $original, $verifyFirst ? $original : $verify);
        [$checked, $submitted] = $verifyFirst ? [$first, $second] : [$second, $first];

        $this->assertSame(200, $checked['status']);
        $identity = ['company_id' => $company->id, 'actor_id' => $owner->id, 'device_id' => $device];
        $this->assertDatabaseCount('mobile_shift_closures', $verifyFirst ? 0 : 1);
        $this->assertDatabaseCount('native_command_receipts', $verifyFirst ? 1 : 0);
        $this->assertSame($verifyFirst ? 0 : 1, DB::table('audit_events')->where('event_key', 'mobile.shift_closure.recorded')->count());
        if ($verifyFirst) {
            $expected = ['version' => 'v1', 'status' => 'not_recorded', 'company_id' => $company->public_id, 'idempotency_key' => $key] + $intent;
            $this->assertDatabaseHas('native_command_receipts', $identity + [
                'command_type' => 'shift_review_v1', 'status' => 'rejected', 'idempotency_key' => 'shift-review:v1:'.hash('sha256', $key),
                'request_hash' => hash('sha256', json_encode($expected, JSON_THROW_ON_ERROR)),
            ]);
        } else {
            $row = MobileShiftClosure::withoutGlobalScopes()->sole();
            $this->assertDatabaseHas('mobile_shift_closures', $identity + [
                'idempotency_key' => $key, 'cash_account_id' => $drawer->id, 'notes' => $intent['notes'], 'shift_date' => $intent['shift_date'],
                'counted_cash' => '17.250000', 'expected_cash' => '0.000000', 'variance' => '17.250000', 'variance_status' => 'OVERAGE',
                'currency_code' => 'ILS', 'currency_minor_units' => 2,
            ]);
            $expected = [
                'success' => true, 'observation_recorded' => true, 'is_shift_closed' => false,
                'id' => $row->public_id, 'shift_closure_id' => $row->public_id, 'shift_date' => $intent['shift_date'],
                'currency' => 'ILS', 'currency_minor_units' => 2, 'expected_cash' => '0.00', 'counted_cash' => '17.25',
                'variance' => '17.25', 'variance_status' => 'OVERAGE', 'closed_at' => $row->closed_at->toIso8601ZuluString(),
            ];
        }
        $this->assertSame($expected, $checked['body']);
        $conflict = $legacy && $verifyFirst;
        $this->assertSame($conflict ? 409 : 200, $submitted['status']);
        if ($conflict) {
            $this->assertSame('IDEMPOTENCY_CONFLICT', $submitted['body']['error']['code']);
        } else {
            $this->assertSame($expected, $submitted['body']);
        }

        $this->assertSame($before, $this->economicState());
        $stored = $this->countState();
        $this->withHeaders($headers)->postJson($uri, $original)->assertStatus($submitted['status'])->assertExactJson($submitted['body']);
        $this->postJson($uri, $verify)->assertOk()->assertExactJson($expected);
        $this->assertSame($stored, $this->countState());
        $this->assertSame($before, $this->economicState());
    }

    /** @return array<string, mixed> */
    private function economicState(): array
    {
        $state = ['sequences' => DB::table('document_sequences')->orderBy('id')->pluck('next_number', 'id')->all()];
        foreach (['posting_batches', 'posting_lines', 'stock_movements', 'customer_payments', 'vendor_payments', 'money_transfers', 'expenses'] as $table) {
            $state[$table] = DB::table($table)->count();
        }

        return $state;
    }

    /** @return array<string, mixed> */
    private function countState(): array
    {
        return [
            'observations' => DB::table('mobile_shift_closures')->get()->map(fn ($row) => (array) $row)->all(),
            'proofs' => DB::table('native_command_receipts')->get()->map(fn ($row) => (array) $row)->all(),
            'audits' => DB::table('audit_events')->where('event_key', 'mobile.shift_closure.recorded')->pluck('id')->all(),
        ];
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $second
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function race(string $uri, array $headers, array $first, array $second): array
    {
        $schema = $this->requireIsolatedDisposableSchema();
        $directory = sys_get_temp_dir().'/mobile_receipt_race_'.bin2hex(random_bytes(8));
        $workers = [];
        $this->assertTrue(mkdir($directory, 0700));
        try {
            foreach (['worker-a' => $first, 'worker-b' => $second] as $slot => $body) {
                $input = ['mode' => 'http', 'http' => compact('uri', 'headers', 'body')];
                if ($slot === 'worker-a') {
                    $input += ['hold_lock_table' => 'companies', 'wait_for_file' => 'release-holder'];
                }
                file_put_contents("$directory/$slot.json", json_encode($input, JSON_THROW_ON_ERROR));
                $worker = new Process([PHP_BINARY, base_path('tests/Support/mobile-receipt-worker.php'), $directory, $slot],
                    base_path(), $schema->environment() + ['APP_KEY' => (string) config('app.key')]);
                $workers[] = $worker;
                $worker->setTimeout(45)->start();
                StrictBarrier::await(fn () => is_file("$directory/$slot.ready"), fn () => $worker->isRunning());
            }
            [$holder, $waiter] = $workers;
            touch("$directory/go-worker-a");
            StrictBarrier::await(fn () => is_file("$directory/worker-a.locked"), fn () => $holder->isRunning());
            $id = trim((string) file_get_contents("$directory/worker-b.connection"));
            touch("$directory/go-worker-b");
            // Require the second connection to be executing the same locking read before release.
            StrictBarrier::await(function () use ($id, $schema): bool {
                foreach (DB::select('SHOW FULL PROCESSLIST') as $row) {
                    $sql = strtolower((string) $row->Info);
                    if ((string) $row->Id === $id && $row->db === $schema->schemaName()
                        && str_contains($sql, 'from `companies`') && str_contains($sql, 'for update')) {
                        return true;
                    }
                }

                return false;
            }, fn () => $holder->isRunning() && $waiter->isRunning());
            touch("$directory/release-holder");
            $results = [];
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $results[] = json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            }

            return [$results[0], $results[1]];
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(0);
                }
            }
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }
}
