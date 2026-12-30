<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\Purchase;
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
$bill = Purchase::where('company_id', $company->id)->where('public_id', $f['bill'])->where('purchase_number', $f['number'])->sole();
$position = $bill->payablePosition();
$stock = ['product_id' => $f['product'], 'warehouse_id' => $f['warehouse']];
$state = $table('inventory_cost_states')->where('product_id', $f['product'])->sole();
$result = [
    'stock' => $amount($table('inventory_balances')->where($stock)->sole()->quantity_base),
    'movementStock' => $amount($table('stock_movements')->where($stock)->sum('quantity_delta_base')),
    'movementValue' => $amount($table('stock_movements')->where($stock)->sum('value_delta_base')),
    'stateStock' => $amount($state->quantity_base), 'stateValue' => $amount($state->inventory_value_base),
    'paid' => $amount($position->activeAllocatedAmount), 'returned' => $amount($position->postedReturnedAmount),
    'due' => $amount($position->outstanding), 'base' => $amount($position->basePosition),
    'payments' => $table('vendor_payments')->where('vendor_id', $bill->vendor_id)->count(),
    'receipt' => null,
];
foreach (['posting_batches', 'posting_lines', 'purchase_returns', 'purchase_return_lines', 'stock_movements',
    'vendor_payments', 'vendor_payment_allocations', 'customer_payments', 'purchases', 'purchase_lines'] as $name) {
    $result['counts'][$name] = $table($name)->count();
}
$returns = $table('purchase_returns')->where('purchase_id', $bill->id);
if ($returns->exists()) {
    $return = $returns->sole();
    $source = ['source_type' => 'purchase_return', 'source_id' => $return->id];
    $original = $table('purchase_lines')->where('purchase_id', $bill->id)->where('product_id', $f['product'])->sole();
    $detail = $table('purchase_return_lines')->where('purchase_return_id', $return->id)->where('purchase_line_id', $original->id)->sole();
    $movement = $table('stock_movements')->where($source)->where($stock)->where('source_line_id', $detail->id)
        ->where('id', $detail->stock_movement_id)->where('reversal_of_id', $original->stock_movement_id)->sole();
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
        'sameVendor' => $return->vendor_id === $bill->vendor_id, 'batch' => $batch->status,
        'reason' => $return->reason, 'total' => $amount($return->grand_total_currency),
        'units' => $amount($detail->quantity), 'cost' => $amount($detail->unit_cost),
        'quantity' => $amount($movement->quantity_delta_base), 'value' => $amount($movement->value_delta_base),
        'journal' => $journal,
    ];
}
echo json_encode($result, JSON_THROW_ON_ERROR);
