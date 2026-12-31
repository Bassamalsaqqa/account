<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\SalaryEntry;
use App\Models\SalaryPayment;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Tests\Support\DisposableMariaDbSchema;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing' || getenv('PHASE8_ALLOW_DISPOSABLE_DB') !== '1'
    || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '3342' || getenv('DB_URL')) {
    exit(1);
}
require 'vendor/autoload.php';
DisposableMariaDbSchema::assertPrimarySchema(getenv('DB_DATABASE'));
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (DB::connection()->getDatabaseName() !== getenv('DB_DATABASE')) {
    exit(1);
}
$meta = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$f = $meta['cases'][$argv[1]];
$company = Company::findOrFail($meta['company_id']);
$user = User::where('email', $meta['user_email'])->sole();
app(CompanyContext::class)->setCompany($company, $user);
setPermissionsTeamId($company->id);
auth()->setUser($user);
$table = fn ($name) => DB::table($name)->where('company_id', $company->id);
$amount = fn ($n) => (string) BigDecimal::of((string) $n)->toScale(6);
$employee = $table('employees')->where('code', $f['employee'])->sole();
$get = fn ($model) => $model::where('company_id', $company->id)->where('employee_id', $employee->id)->get();
$entries = $get(SalaryEntry::class);
$payments = $get(SalaryPayment::class);
$ids = [];
foreach ([...$entries, ...$payments] as $doc) {
    app(\App\Services\Phase7\Phase7History::class)->validate($doc);
    $ids[] = $doc->posting_batch_id;
}
$entry = $entries->first();
$payment = $payments->first();
$allocations = $table('salary_payment_allocations')->whereIn('salary_payment_id', $payments->modelKeys())->get();
if (($entry && $amount($entry->base_salary) !== '100.000000')
    || ($payment && ($amount($payment->amount) !== '20.010000' || count($allocations) !== 1
        || $allocations->first()->salary_entry_id !== $entry?->id
        || $amount($allocations->first()->allocated_amount) !== '20.010000'))) {
    exit(1);
}
echo json_encode(['entries' => $entries->count(), 'payments' => $payments->count(),
    'entry' => $entry?->status ?? 'none', 'payment' => $payment?->status ?? 'none',
    'allocations' => $allocations->where('status', 'active')->count(),
    'reversed' => $allocations->where('status', 'reversed')->count(),
    'inverse' => $table('posting_batches')->whereIn('reversal_of_id', $ids)->count(),
    'healthy' => app(\App\Services\Accounting\Phase7ReconciliationService::class)->reconcile($company)->isHealthy
        && app(\App\Services\Accounting\AccountingReconciliationService::class)->reconcile($company)->isHealthy], JSON_THROW_ON_ERROR);
