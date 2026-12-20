<?php

declare(strict_types=1);

use App\Actions\Expenses\PostExpenseAction;
use App\Actions\Money\IssueCheckAction;
use App\Actions\Payroll\PostEmployeeAdvanceAction;
use App\Actions\Payroll\PostSalaryPaymentAction;
use App\Exceptions\IdempotencyConflictException;
use App\Models\Company;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\DisposableMariaDbSchema;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$settings = DisposableMariaDbSchema::testSettings();
if (getenv('DB_HOST') !== $settings['HOST'] || getenv('DB_PORT') !== $settings['PORT']
    || (string) getenv('DB_URL') !== '' || is_file((string) getenv('APP_CONFIG_CACHE'))) {
    throw new RuntimeException('Payment retry worker requires the isolated test connection.');
}
DisposableMariaDbSchema::assertPrimarySchema((string) getenv('DB_DATABASE'));
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DisposableMariaDbSchema::assertPrimarySchema(DB::connection()->getDatabaseName());

[$companyId, $ownerId, [$action, $data], $identical] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (! in_array($action, [PostExpenseAction::class, PostEmployeeAdvanceAction::class, PostSalaryPaymentAction::class, IssueCheckAction::class], true)) {
    throw new RuntimeException('Unexpected payment action.');
}

$company = Company::findOrFail($companyId);
$owner = User::findOrFail($ownerId);
auth()->setUser($owner);
app(CompanyContext::class)->setCompany($company, $owner);
setPermissionsTeamId($company->id);

DB::connection()->beforeExecuting(static function (string $sql): void {
    static $signalled = false;

    if (! $signalled && preg_match('/\bfrom `companies` .*for update/i', $sql)) {
        $signalled = true;
        fwrite(STDOUT, 'locking:');
    }
});

try {
    $submit = static fn () => app($action)->execute($company, $owner, $data);
    if ($identical) {
        $result = $submit();
    } else {
        // Start a consistent read before the winner commits. A plain snapshot lookup would miss it.
        $result = DB::transaction(static function () use ($submit, $companyId) {
            Company::findOrFail($companyId);

            return $submit();
        });
    }
    echo 'posted-'.$result->id;
} catch (IdempotencyConflictException) {
    echo 'conflict';
}
