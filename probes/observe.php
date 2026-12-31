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
$grant = DB::table('assistant_statement_consents as c')->join('public_shares as s', 's.id', '=', 'c.share_id')
    ->where('c.company_id', $company->id)->where('c.customer_id', $customer->id)
    ->where('s.public_id', $f['share'])->where('s.created_by', $user->id)
    ->where('c.from_date', $f['from'])->where('c.to_date', $f['to'])->select('c.*')->sole();
$reviews = DB::table('assistant_statement_reviews')->where('company_id', $company->id)
    ->where('actor_id', $user->id)->where('consent_id', $grant->id)->where('share_ref', $f['share']);
$terminal = (clone $reviews)->where('state', 'simulated')->whereNotNull('approval_key')->whereNotNull('simulated_at');
// Global counts are intentional in this single-use synthetic schema, including unbound deliveries.
echo json_encode([
    'reviews' => $reviews->count(),
    'pending' => (clone $reviews)->where('state', 'pending')->whereNull('approval_key')->whereNull('simulated_at')->count(),
    'terminal' => $terminal->count(),
    'captures' => DB::table('assistant_statement_simulations')->where('share_id', $grant->share_id)
        ->where('content_hash', $grant->content_hash)->whereIn('review_id', $terminal->select('id'))->count(),
    'allReviews' => DB::table('assistant_statement_reviews')->count(),
    'allCaptures' => DB::table('assistant_statement_simulations')->count(),
    'shares' => DB::table('public_shares')->count(),
    'outbox' => DB::table('assistant_message_outbox')->count(),
    'events' => DB::table('assistant_message_events')->count(),
    'jobs' => DB::table('jobs')->count(),
    'aliases' => DB::table('assistant_customer_aliases')->count(),
    'operations' => DB::table('assistant_operations')->count(),
], JSON_THROW_ON_ERROR);
