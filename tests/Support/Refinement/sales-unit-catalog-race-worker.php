<?php

declare(strict_types=1);

use App\Actions\Inventory\PostOpeningStockAction;
use App\Application\Commands\ImmediateSaleCommands;
use App\Application\Commands\SalesInvoiceCommands;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\Company;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Sales\SalesProductSelection;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\DisposableMariaDbSchema;
use Tests\Support\StrictBarrier;

require dirname(__DIR__, 3).'/vendor/autoload.php';

DisposableMariaDbSchema::testSettings();
if (getenv('DB_HOST') !== DisposableMariaDbSchema::testSettings()['HOST']
    || getenv('DB_PORT') !== DisposableMariaDbSchema::testSettings()['PORT']) {
    throw new RuntimeException('Sales unit catalog race destination refused.');
}
DisposableMariaDbSchema::assertPrimarySchema((string) getenv('DB_DATABASE'));

$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

DisposableMariaDbSchema::assertPrimarySchema((string) DB::connection()->getDatabaseName());

$directory = $argv[1] ?? '';
$slot = $argv[2] ?? '';

if (! preg_match('/^worker-[ab]$/D', $slot)
    || ! preg_match('/^sales_unit_catalog_race_[a-f0-9]{16}$/D', basename($directory))
    || realpath(dirname($directory)) !== realpath(sys_get_temp_dir())) {
    throw new RuntimeException('Unowned sales unit catalog race directory.');
}

$payloadPath = $directory.'/'.$slot.'.json';
if (! is_file($payloadPath) || filesize($payloadPath) > 65536) {
    throw new RuntimeException('Sales unit catalog race payload refused.');
}

$input = json_decode((string) file_get_contents($payloadPath), true, 512, JSON_THROW_ON_ERROR);
$operation = (string) ($input['operation'] ?? '');
$useSessionDefaults = ($input['use_session_defaults'] ?? false) === true;
$staleSnapshot = isset($input['snapshot']) && ! $useSessionDefaults;

$holdTable = isset($input['hold_lock_table']) && is_string($input['hold_lock_table'])
    ? $input['hold_lock_table']
    : null;
$waitForFile = isset($input['wait_for_file']) && is_string($input['wait_for_file'])
    ? $input['wait_for_file']
    : null;

$lockSignaled = false;
$barrier = new StrictBarrier;

if ($holdTable !== null) {
    DB::listen(static function ($query) use ($holdTable, $directory, $slot, $waitForFile, &$lockSignaled, $barrier): void {
        $sql = strtolower($query->sql);
        if (! $lockSignaled && $barrier->observe($sql, $holdTable)) {
            $lockSignaled = true;
            file_put_contents($directory.'/'.$slot.'.locked', 'locked');
            if ($waitForFile === null || ! preg_match('/^[a-z0-9._-]+$/D', $waitForFile)) {
                throw new RuntimeException('Explicit held-lock release ACK is required; timed holds are unqualified.');
            }
            $timeout = microtime(true) + 20;
            while (! is_file($directory.'/'.$waitForFile)) {
                if (microtime(true) > $timeout) {
                    throw new RuntimeException('Held-lock release ACK deadline expired.');
                }
                usleep(1000);
            }
        }
    });
}

file_put_contents($directory.'/'.$slot.'.connection', (string) DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
file_put_contents($directory.'/'.$slot.'.ready', 'ready');

$deadline = microtime(true) + 30;
while (! is_file($directory.'/go') && ! is_file($directory.'/go-'.$slot)) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Sales unit catalog race barrier timeout waiting for go.');
    }
    usleep(1000);
}

$company = Company::query()->findOrFail((int) $input['company_id']);
$actor = User::query()->findOrFail((int) $input['actor_id']);
auth()->login($actor);
app()->setLocale((string) ($actor->locale ?: 'en'));
app(CompanyContext::class)->setCompany($company, $actor);
setPermissionsTeamId($company->id);

$execute = static function () use ($operation, $company, $actor, $input): array {
    return match ($operation) {
        'select_product' => [
            'outcome' => 'ok',
            'selected' => app(SalesProductSelection::class)->select(
                (int) $input['product_id'],
                isset($input['product_unit_id']) ? (int) $input['product_unit_id'] : null,
                (string) $input['exchange_rate'],
                isset($input['warehouse_id']) ? (int) $input['warehouse_id'] : null,
            ),
        ],
        'available_quantities' => [
            'outcome' => 'ok',
            'availability' => app(SalesProductSelection::class)->availableQuantities(
                (array) $input['lines'],
                (string) $input['exchange_rate'],
                isset($input['warehouse_id']) ? (int) $input['warehouse_id'] : null,
            ),
        ],
        'catalog_update_product' => (static function () use ($company, $actor, $input): array {
            $product = Product::where('company_id', $company->id)->findOrFail((int) $input['product_id']);
            $updated = app(ProductCatalogService::class)->updateProduct($product, (array) $input['data'], $actor->id);

            return [
                'outcome' => 'ok',
                'product' => $updated->only(['id', 'base_unit_id', 'default_sale_price_base', 'name_ar', 'name_en', 'active', 'track_stock']),
            ];
        })(),
        'catalog_remove_alternate_unit' => (static function () use ($company, $input): array {
            $product = Product::where('company_id', $company->id)->findOrFail((int) $input['product_id']);
            app(ProductCatalogService::class)->removeAlternateUnit($product, (int) $input['product_unit_id']);

            return ['outcome' => 'ok'];
        })(),
        'catalog_add_barcode' => (static function () use ($company, $input): array {
            $product = Product::where('company_id', $company->id)->findOrFail((int) $input['product_id']);
            $barcode = app(ProductCatalogService::class)->addBarcode($product, (string) $input['barcode'], (int) $input['unit_id'], true);

            return ['outcome' => 'ok', 'barcode_id' => $barcode->id];
        })(),
        'post_opening_stock' => (static function () use ($company, $actor, $input): array {
            $product = Product::where('company_id', $company->id)->findOrFail((int) $input['product_id']);
            $warehouse = Warehouse::where('company_id', $company->id)->findOrFail((int) $input['warehouse_id']);
            $result = app(PostOpeningStockAction::class)->execute(
                company: $company,
                product: $product,
                warehouse: $warehouse,
                quantity: Quantity::of('2'),
                unitCostBase: '10.000000',
                user: $actor,
                idempotencyKey: (string) $input['key'],
                unitId: (int) $input['unit_id'],
                movementDate: '2026-10-01',
            );

            return ['outcome' => 'ok', 'movement_id' => $result['movement']->id, 'batch_id' => $result['batch']?->id];
        })(),
        'catalog_update_alternate_unit' => (static function () use ($company, $input): array {
            $product = Product::where('company_id', $company->id)->findOrFail((int) $input['product_id']);
            $pu = app(ProductCatalogService::class)->addOrUpdateAlternateUnit(
                $product,
                (int) $input['unit_id'],
                (string) $input['conversion_to_base'],
                (bool) $input['is_default_sale'],
                (bool) $input['is_default_purchase'],
            );

            return [
                'outcome' => 'ok',
                'product_unit' => $pu->only(['id', 'unit_id', 'conversion_to_base', 'is_base', 'is_default_sale', 'active']),
            ];
        })(),
        'sales_create_draft' => (static function () use ($company, $actor, $input): array {
            $invoice = app(SalesInvoiceCommands::class)->create(
                $company,
                $actor,
                (array) $input['payload'],
                (string) $input['key'],
            );
            $line = $invoice->lines()->firstOrFail();

            return [
                'outcome' => 'ok',
                'invoice_id' => (int) $invoice->id,
                'status' => (string) $invoice->status,
                'grand_total_currency' => (string) $invoice->grand_total_currency,
                'line' => [
                    'product_unit_id' => (int) $line->product_unit_id,
                    'unit_conversion_ratio' => (string) $line->unit_conversion_ratio,
                    'quantity' => (string) $line->quantity,
                    'quantity_base' => (string) $line->quantity_base,
                    'unit_price' => (string) $line->unit_price,
                ],
            ];
        })(),
        'sales_execute_invoice' => (static function () use ($company, $actor, $input): array {
            $invoice = SalesInvoice::where('company_id', $company->id)->findOrFail((int) $input['invoice_id']);
            $posted = app(SalesInvoiceCommands::class)->execute(
                $invoice,
                $actor,
                (string) $input['token'],
                (string) $input['key'],
            );

            return [
                'outcome' => 'ok',
                'invoice_id' => (int) $posted->id,
                'status' => (string) $posted->status,
                'invoice_number' => (string) $posted->invoice_number,
                'posting_batch_id' => (int) $posted->posting_batch_id,
                'grand_total_currency' => (string) $posted->grand_total_currency,
            ];
        })(),
        'sales_execute_immediate' => (static function () use ($company, $actor, $input): array {
            $invoice = SalesInvoice::where('company_id', $company->id)->findOrFail((int) $input['invoice_id']);
            $executed = app(ImmediateSaleCommands::class)->execute(
                $invoice,
                $actor,
                (string) $input['token'],
                (string) $input['key'],
            );

            return [
                'outcome' => 'ok',
                'invoice_id' => (int) $executed['invoice']->id,
                'status' => (string) $executed['invoice']->status,
                'invoice_number' => (string) $executed['invoice']->invoice_number,
                'posting_batch_id' => (int) $executed['invoice']->posting_batch_id,
                'payment_id' => $executed['payment']?->id,
                'grand_total_currency' => (string) $executed['invoice']->grand_total_currency,
            ];
        })(),
        default => throw new RuntimeException("Unsupported race operation [{$operation}]."),
    };
};

if ($staleSnapshot) {
    // Exercise the application guard with current locking reads on MariaDB 11.6+.
    // Its stricter mode can abort at the lock before the guard observes the reference.
    if (DB::selectOne("SHOW SESSION VARIABLES LIKE 'innodb_snapshot_isolation'") !== null) {
        DB::statement('SET SESSION innodb_snapshot_isolation = OFF');
    }
    DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
}

$session = (array) DB::selectOne('SELECT VERSION() AS version, @@SESSION.tx_isolation AS isolation');
$session['snapshot_isolation'] = DB::selectOne("SHOW SESSION VARIABLES LIKE 'innodb_snapshot_isolation'")->Value ?? null;

try {
    if (isset($input['snapshot'])) {
        $result = DB::transaction(static function () use ($company, $input, $directory, $slot, $execute, $staleSnapshot): array {
            $table = (string) $input['snapshot'];
            $reference = DB::table($table)->where('company_id', $company->id);
            $reference = match ($table) {
                'sales_invoice_lines' => $reference->where('product_unit_id', (int) $input['product_unit_id']),
                'product_units' => $reference->where('id', (int) $input['product_unit_id'])->where('product_id', (int) $input['product_id']),
                'stock_movements', 'product_barcodes' => $reference->where('product_id', (int) $input['product_id'])
                    ->where('unit_id', (int) $input['unit_id']),
                default => throw new RuntimeException("Unsupported snapshot reference [{$table}]."),
            };
            $expected = $table === 'product_units';
            if ($reference->exists() !== $expected) {
                throw new RuntimeException('Unexpected reference state in the initial snapshot.');
            }

            touch($directory.'/'.$slot.'.snapshot');
            StrictBarrier::await(fn (): bool => is_file($directory.'/release-holder'), fn (): bool => is_dir($directory));
            if ($reference->exists() !== ($staleSnapshot ? $expected : ! $expected)) {
                throw new RuntimeException('The reference did not reflect the expected transaction isolation after the competing commit.');
            }

            return $execute();
        });
    } else {
        $result = $execute();
    }
} catch (Throwable $e) {
    $result = [
        'outcome' => 'exception',
        'exception' => $e::class,
        'status' => $e instanceof HttpException ? $e->getStatusCode() : null,
        'message' => $e->getMessage(),
    ];
}

if ($holdTable !== null) {
    $barrier->requireHeld();
}

echo json_encode($result + ['session' => $session], JSON_THROW_ON_ERROR);
