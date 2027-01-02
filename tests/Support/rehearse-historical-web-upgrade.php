<?php

declare(strict_types=1);

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Models\Company;
use App\Models\Customer;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\Operations\ReconciliationOrchestratorService;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\DisposableMariaDbSchema;

const B16 = '6a5656ecc33d4a7855edc20b84f5c6808099fd7d';
const AMOUNTS = ['12.34', '23.45', '34.56', '45.67'];

function verify(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

function readInvoices(Company $company, Customer $customer, int $count): void
{
    $rows = SalesInvoice::with('lines')->orderBy('id')->get();
    verify($rows->count() === $count && $rows->pluck('invoice_number')->unique()->count() === $count, 'Invoice count or numbering mismatch.');
    if ($count === 0) {
        return;
    }
    $sequence = DB::table('document_sequences')->where('company_id', $company->id)->where('document_type', 'sales_invoice')->sole();
    verify((int) $sequence->next_number === $count + 1, 'Unexpected sales sequence.');
    foreach ($rows as $i => $invoice) {
        $number = $sequence->prefix.($sequence->year ? '-'.$sequence->year : '').'-'.str_pad((string) ($i + 1), (int) $sequence->padding, '0', STR_PAD_LEFT);
        verify($invoice->invoice_number === $number, 'Unexpected invoice number.');
        verify($invoice->company_id === $company->id && $invoice->customer_id === $customer->id
            && $invoice->status === SalesInvoice::STATUS_POSTED && filled($invoice->invoice_number)
            && $invoice->posting_batch_id !== null && $invoice->currency_code === 'ILS'
            && $invoice->lines->sole()->item_description === "Service $i"
            && BigDecimal::of($invoice->grand_total_base)->isEqualTo(AMOUNTS[$i]), 'Posted invoice read mismatch.');
    }
}

// Each invocation boots only its archive's autoloader and application.
function stage(int $index): void
{
    $root = getcwd();
    require $root.'/vendor/autoload.php';
    require $root.'/tests/Support/DisposableMariaDbSchema.php';
    verify(getenv('DB_HOST') === '127.0.0.1' && getenv('DB_PORT') === getenv('PHASE8_TEST_DB_PORT'), 'Expected numeric test loopback.');
    DisposableMariaDbSchema::assertPrimarySchema((string) getenv('DB_DATABASE'));
    $app = require $root.'/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    verify($app->environment('testing') && base_path() === $root && ! $app->configurationIsCached()
        && DB::getDefaultConnection() === 'mysql' && config('database.connections.mysql.host') === getenv('DB_HOST')
        && (string) config('database.connections.mysql.port') === getenv('DB_PORT')
        && ! config('database.connections.mysql.unix_socket') && ! config('database.connections.mysql.url'), 'Unsafe application configuration.');
    DisposableMariaDbSchema::assertPrimarySchema(DB::connection()->getDatabaseName());
    DisposableMariaDbSchema::assertPrimarySchema(DB::selectOne('SELECT DATABASE() AS db')->db);
    verify((int) DB::scalar('SELECT @@port') === (int) getenv('DB_PORT'), 'Unexpected server port.');
    Carbon::setTestNow('2027-01-02 12:00:00');
    $candidate = $index % 2 === 1;
    $groups = ['ai_assistant', 'subscriptions', 'mobile'];
    if ($candidate) {
        array_push($groups, 'assistant_platform', 'assistant_media', 'assistant_messaging');
    }
    foreach ($groups as $group) {
        verify(is_array(config($group)) && config($group === 'subscriptions' ? 'subscriptions.enforcement_enabled' : "$group.enabled") === false, "Unexpected $group gate.");
        foreach (Arr::dot(config($group)) as $key => $value) {
            if (str_ends_with($key, 'enabled') || in_array($key, ['provider_approved', 'statement_sharing'], true)) {
                verify($value === false, "Open gate $group.$key");
            }
        }
    }
    if ($index !== 2) {
        verify($kernel->call('migrate', ['--force' => true]) === 0, 'Migration failed.');
        $expected = array_map(fn ($path) => basename($path, '.php'), glob(database_path('migrations/*.php')));
        sort($expected);
        verify(DB::table('migrations')->pluck('migration')->sort()->values()->all() === $expected, 'Migration set mismatch.');
    }
    if ($index > 0) {
        $platform = DB::table('assistant_platform')->sole();
        verify((int) $platform->id === 1 && (int) $platform->enabled === 0 && (int) $platform->alerts === 0
            && ! DB::table('assistant_entitlements')->where('paid', true)->exists()
            && ! DB::table('assistant_provider_routes')->exists(), 'Unexpected assistant activation.');
    }
    if ($index === 0) {
        $owner = User::forceCreate([
            'public_id' => (string) Str::ulid(),
            'name' => 'Synthetic owner', 'email' => 'owner@example.invalid',
            'email_verified_at' => now(), 'password' => bcrypt(bin2hex(random_bytes(32))), 'locale' => 'en',
        ]);
        $company = app(CreateCompanyAction::class)->execute($owner, [
            'name_ar' => 'شركة اختبار', 'name_en' => 'Synthetic trader', 'base_currency_code' => 'ILS',
        ]);
    } else {
        $owner = User::sole();
        $company = Company::sole();
    }
    auth()->setUser($owner);
    app(CompanyContext::class)->setCompany($company, $owner);
    setPermissionsTeamId($company->id);
    $customer = $index === 0 ? Customer::create([
        'company_id' => $company->id, 'created_by' => $owner->id,
        'name_ar' => 'عميل اختبار', 'name_en' => 'Synthetic customer', 'preferred_locale' => 'en',
    ]) : Customer::sole();
    verify(! DB::table('platform_subscriptions')->where('enforcement_enabled', true)->exists(), 'Tenant enforcement enabled.');
    readInvoices($company, $customer, $index);
    $draft = app(CreateSalesInvoiceDraftAction::class)->execute($company, $owner, [
        'customer_id' => $customer->id, 'currency_code' => 'ILS', 'exchange_rate' => '1',
        'issue_date' => now($company->timezone)->toDateString(),
        'lines' => [['item_description' => "Service $index", 'quantity' => '1', 'unit_price' => AMOUNTS[$index]]],
    ]);
    app(PostSalesInvoiceAction::class)->execute($draft, $owner);
    readInvoices($company, $customer, $index + 1);
    $audit = app(ReconciliationOrchestratorService::class)->run($company->public_id, true);
    verify($audit->status === 'HEALTHY' && $audit->companiesAudited === 1 && ! $audit->hasNonzeroFindings()
        && count($audit->domainSummary) === 6, 'Incomplete or unhealthy audit.');
    foreach (['accounting', 'inventory', 'sales', 'payables', 'money', 'phase7'] as $domain) {
        $result = $audit->domainSummary[$domain];
        verify($result['healthy'] && $result['violation_count'] === 0, "Failed $domain audit.");
    }
    echo "verified-$index";
}

if (($argv[1] ?? '') === '--stage' && in_array($argv[2] ?? '', ['0', '1', '2', '3'], true)) {
    try {
        stage((int) $argv[2]);
    } catch (Throwable $error) {
        fwrite(STDERR, $error::class.' at '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
        exit(1);
    }
    exit;
}

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$settings = DisposableMariaDbSchema::testSettings();
verify($settings['HOST'] === '127.0.0.1', 'Expected numeric test loopback.');
verify($argc === 2 && preg_match('/^[a-f0-9]{40}$/D', $argv[1]) === 1, 'Supply the reviewed candidate HEAD SHA.');
$candidate = $argv[1];
$work = sys_get_temp_dir().'/web-upgrade-'.bin2hex(random_bytes(12));
verify(mkdir($work, 0700), 'Cannot create workspace.');
$schema = null;
try {
    $clean = array_fill_keys(array_keys(getenv() + $_SERVER + $_ENV), false);
    $run = static function (array $command, string $cwd, array $env = []) use ($clean, $work): string {
        $process = new Process($command, $cwd, $env + ['PATH' => getenv('PATH'), 'HOME' => $work, 'TMPDIR' => $work] + $clean);
        $process->setTimeout(300);
        $process->run();
        if (! $process->isSuccessful()) {
            if ($command[0] === PHP_BINARY && preg_match('/^[\w\\\\]+ at [\w.-]+:\d+$/D', trim($process->getErrorOutput()))) {
                fwrite(STDERR, $process->getErrorOutput());
            }
            throw new RuntimeException('Failed command '.$command[0].' (exit '.$process->getExitCode().')');
        }

        return trim($process->getOutput());
    };
    verify($run(['git', 'rev-parse', 'HEAD'], $root) === $candidate, 'Unexpected candidate.');
    $run(['git', 'merge-base', '--is-ancestor', B16, $candidate], $root);
    $changes = $run(['git', 'diff', '--name-status', B16, $candidate, '--', 'database/migrations', 'database/schema'], $root);
    foreach (explode("\n", $changes) as $change) {
        verify(preg_match('/^A\tdatabase\/migrations\/[^\/]+\.php$/D', $change) === 1, 'Expected additive migrations only.');
    }
    $cache = getenv('COMPOSER_CACHE_DIR');
    verify(is_string($cache) && str_starts_with($cache, '/') && is_dir($cache), 'Specify an absolute offline COMPOSER_CACHE_DIR.');
    foreach ([B16, $candidate] as $sha) {
        echo "Preparing $sha offline\n";
        $dir = "$work/$sha";
        mkdir($dir, 0700);
        $run(['git', 'archive', '--format=tar', "--output=$work/source.tar", $sha], $root);
        $run(['tar', '-xf', "$work/source.tar"], $dir);
        verify(! file_exists("$dir/.env"), 'Unexpected environment file.');
        $run(['composer', 'install', '--no-dev', '--no-interaction', '--no-scripts', '--no-plugins', '--prefer-dist', '--no-progress'], $dir,
            ['COMPOSER_DISABLE_NETWORK' => '1', 'COMPOSER_CACHE_DIR' => $cache, 'COMPOSER_CACHE_READ_ONLY' => '1']);
    }
    $server = new PDO('mysql:host=127.0.0.1;port='.$settings['PORT'], $settings['USERNAME'], $settings['PASSWORD']);
    verify((int) $server->query('SELECT @@port')->fetchColumn() === (int) $settings['PORT'], 'Unexpected test port.');
    unset($server);
    $schema = DisposableMariaDbSchema::create();
    $db = $schema->createSeparatePdo();
    verify(str_contains($db->query('SELECT VERSION()')->fetchColumn(), 'MariaDB'), 'MariaDB required.');
    $env = $schema->environment() + ['APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'];
    foreach (['HOST', 'PORT', 'USERNAME', 'PASSWORD'] as $key) {
        $env['PHASE8_TEST_DB_'.$key] = $env['DB_'.$key];
    }
    $history = [];
    foreach ([B16, $candidate, B16, $candidate] as $i => $sha) {
        echo "Stage $i $sha\n";
        verify($run([PHP_BINARY, __FILE__, '--stage', (string) $i], "$work/$sha", $env) === "verified-$i", 'Missing stage confirmation.');
        foreach (['migrations', 'sales_invoices', 'sales_invoice_lines', 'posting_batches', 'posting_lines'] as $table) {
            $rows = $db->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
            $prior = $history[$table] ?? [];
            verify(array_slice($rows, 0, count($prior)) === $prior, "Changed history in $table.");
            if ($table === 'migrations' && $i >= 2) {
                verify($rows === $prior, 'Expanded migration ledger changed.');
            } else {
                verify(count($rows) > count($prior), "No new records in $table.");
            }
            $history[$table] = $rows;
        }
        echo 'Gates off, six healthy domains, preserved history '.json_encode(array_map('count', $history), JSON_THROW_ON_ERROR).PHP_EOL;
    }
} finally {
    unset($db);
    try {
        $schema?->drop();
    } finally {
        verify((new Filesystem)->deleteDirectory($work), 'Workspace cleanup failed.');
    }
}
