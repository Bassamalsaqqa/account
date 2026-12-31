<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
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
$customer = DB::table('customers')->where('company_id', $company->id)->where('code', $f['code'])->sole();
if ($customer->public_id !== $f['id']) exit(1);
// Global counts are intentional in this single-use synthetic schema, including unbound deliveries.
echo json_encode([
    'shares' => DB::table('public_shares')->count(),
    'outbox' => DB::table('assistant_message_outbox')->count(),
    'events' => DB::table('assistant_message_events')->count(),
    'jobs' => DB::table('jobs')->count(),
], JSON_THROW_ON_ERROR);
