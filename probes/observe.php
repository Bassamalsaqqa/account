<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\EmployeeAdvance;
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
$advances = EmployeeAdvance::where('company_id', $company->id)->where('employee_id', $employee->id)->get();
$advance = $advances->first();
$inverse = 0;
if ($advance) {
    app(\App\Services\Phase7\Phase7History::class)->validate($advance);
    $inverse = $table('posting_batches')->where('reversal_of_id', $advance->posting_batch_id)->count();
}
echo json_encode(['count' => $advances->count(), 'state' => $advance?->status ?? 'none',
    'number' => $advance?->advance_number, 'amount' => $amount($advance?->amount ?? '0'), 'inverse' => $inverse,
    'healthy' => app(\App\Services\Accounting\Phase7ReconciliationService::class)->reconcile($company)->isHealthy
        && app(\App\Services\Accounting\AccountingReconciliationService::class)->reconcile($company)->isHealthy], JSON_THROW_ON_ERROR);
