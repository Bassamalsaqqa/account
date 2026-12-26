<?php

declare(strict_types=1);

namespace Tests\Feature\Mobile;

use App\Actions\Company\CreateCompanyAction;
use App\Models\Currency;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\Unit;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\Support\StrictBarrier;
use Tests\TestCase;

final class ProductCreationConcurrencyTest extends TestCase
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

    #[TestWith([false, false, false])]
    #[TestWith([false, true, false])]
    #[TestWith([true, false, true])]
    #[TestWith([true, true, true])]
    public function test_contending_product_posts_converge_on_one_outcome(bool $retryA, bool $retryB, bool $reject): void
    {
        $schema = $this->enterIsolatedDisposableSchema();
        Currency::updateOrCreate(['code' => 'ILS'], ['name' => 'Shekel', 'symbol' => 'ILS', 'minor_units' => 2, 'active' => true]);
        $actor = User::factory()->create();
        $company = app(CreateCompanyAction::class)->execute($actor, ['name_ar' => 'متجر', 'base_currency_code' => 'ILS']);
        app(CompanyContext::class)->setCompany($company, $actor);
        $token = 'st_m_'.bin2hex(random_bytes(32));
        $device = (string) Str::uuid();
        MobileDevice::create(['device_id' => $device, 'device_name' => 'Phone', 'user_id' => $actor->id]);
        MobileAccessToken::create([
            'token_hash' => hash('sha256', $token), 'device_id' => $device, 'user_id' => $actor->id,
            'company_id' => $company->id, 'password_epoch' => $actor->refresh()->mobilePasswordEpoch(), 'expires_at' => now()->addHour(),
        ]);
        $unit = Unit::firstOrFail();
        if ($reject) {
            $unit->update(['active' => false]);
        }
        $http = [
            'method' => 'POST', 'uri' => "/api/mobile/v1/companies/{$company->public_id}/products",
            'headers' => ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json'],
            'body' => json_encode([
                'barcode' => '00123', 'base_unit_id' => $unit->public_id, 'name_ar' => 'شاي', 'name_en' => '', 'price_ils' => '7.50',
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ];

        $directory = sys_get_temp_dir().'/mobile_receipt_race_'.bin2hex(random_bytes(12));
        $this->assertTrue(mkdir($directory, 0700));
        $workers = [];
        try {
            foreach (['worker-a', 'worker-b'] as $slot) {
                $input = ['mode' => 'http', 'http' => $http];
                if ($slot === 'worker-a' ? $retryA : $retryB) {
                    $input['http']['headers']['X-Product-Create-Recovery'] = 'v1';
                }
                if ($slot === 'worker-a') {
                    $input += ['hold_lock_table' => 'companies', 'wait_for_file' => 'release-holder'];
                }
                file_put_contents($directory.'/'.$slot.'.json', json_encode($input, JSON_THROW_ON_ERROR));
                $worker = new Process([PHP_BINARY, base_path('tests/Support/mobile-receipt-worker.php'), $directory, $slot], base_path(), $schema->environment());
                $workers[$slot] = $worker;
                $worker->setTimeout(45)->start();
                StrictBarrier::await(fn () => is_file($directory.'/'.$slot.'.ready'), fn () => $worker->isRunning());
            }
            touch($directory.'/go-worker-a');
            StrictBarrier::await(fn () => is_file($directory.'/worker-a.locked'), fn () => $workers['worker-a']->isRunning());
            $connection = trim((string) file_get_contents($directory.'/worker-b.connection'));
            touch($directory.'/go-worker-b');
            StrictBarrier::await(function () use ($schema, $connection): bool {
                foreach (DB::select('SHOW FULL PROCESSLIST') as $row) {
                    $sql = strtolower((string) $row->Info);
                    if ((string) $row->Id === $connection && $row->db === $schema->schemaName()
                        && str_contains($sql, 'from `companies`') && str_contains($sql, 'for update')) {
                        return true;
                    }
                }

                return false;
            }, fn () => $workers['worker-a']->isRunning() && $workers['worker-b']->isRunning());
            touch($directory.'/release-holder');
            $results = [];
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
            if ($reject) {
                $this->assertSame([422, $retryB ? 422 : 409], array_column($results, 'status'));
                $this->assertSame('PRODUCT_CREATE_REJECTED', $results[0]['body']['error']['code']);
                $this->assertSame(hash('sha256', $http['body']), $results[0]['body']['error']['details']['request_sha256']);
                if ($retryB) {
                    $this->assertSame('true', $results[1]['headers']['X-Idempotent-Replay']);
                    $this->assertEquals($results[0]['body'], $results[1]['body']);
                } else {
                    $this->assertSame('IDEMPOTENCY_KEY_CONFLICT', $results[1]['body']['error']['code']);
                }
                $this->assertDatabaseCount('native_command_receipts', 1);
                $this->assertDatabaseHas('native_command_receipts', ['status' => 'rejected', 'entity_id' => null]);
                foreach (['products', 'product_units', 'product_barcodes'] as $table) {
                    $this->assertDatabaseCount($table, 0);
                }

                return;
            }
            $this->assertSame([201, 200], array_column($results, 'status'));
            $this->assertSame('true', $results[1]['headers']['X-Idempotent-Replay']);
            $this->assertEquals($results[0]['body'], $results[1]['body']);
            $this->assertDatabaseHas('products', ['public_id' => $results[0]['body']['id']]);
            foreach (['products', 'product_units', 'product_barcodes', 'native_command_receipts'] as $table) {
                $this->assertDatabaseCount($table, 1);
            }
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
            File::deleteDirectory($directory);
        }
    }
}
