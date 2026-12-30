<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\SalesInvoice;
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
$invoice = SalesInvoice::where('company_id', $company->id)->where('invoice_number', $f['invoice'])->sole();
$summary = $invoice->calculateFinancialSummary();
$stock = ['product_id' => $f['product'], 'warehouse_id' => $f['warehouse']];
$result = [
    'stock' => $amount($table('inventory_balances')->where($stock)->sole()->quantity_base),
    'movementStock' => $amount($table('stock_movements')->where($stock)->sum('quantity_delta_base')),
    'paid' => $amount($summary['paid']), 'credit' => $amount($summary['returned']),
    'outstanding' => $amount($summary['outstanding']),
    'payments' => $table('customer_payments')->where('customer_id', $invoice->customer_id)->count(),
    'receipt' => null,
];
foreach (['posting_batches', 'posting_lines', 'sales_returns', 'sales_return_lines', 'stock_movements', 'customer_payments'] as $name) {
    $result['counts'][$name] = $table($name)->count();
}
$returns = $table('sales_returns')->where('sales_invoice_id', $invoice->id);
if ($returns->exists()) {
    $return = $returns->sole();
    $source = ['source_type' => 'sales_return', 'source_id' => $return->id];
    $movement = $table('stock_movements')->where($source)->where($stock)->sole();
    $batch = $table('posting_batches')->where($source)->where('id', $return->posting_batch_id)->sole();
    $journal = [];
    foreach ($table('posting_lines')->where('posting_batch_id', $batch->id)->get() as $line) {
        $account = $table('ledger_accounts')->where('id', $line->ledger_account_id)->sole()->system_key;
        if (isset($journal[$account])) {
            exit(1);
        }
        $journal[$account] = [$amount($line->debit_base), $amount($line->credit_base)];
    }
    $result['receipt'] = [
        'number' => $return->return_number, 'id' => $return->public_id, 'status' => $return->status,
        'sameCustomer' => $return->customer_id === $invoice->customer_id, 'batch' => $batch->status,
        'quantity' => $amount($movement->quantity_delta_base), 'value' => $amount($movement->value_delta_base),
        'journal' => $journal,
    ];
}
echo json_encode($result, JSON_THROW_ON_ERROR);
