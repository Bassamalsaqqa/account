<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Actions\Purchasing\StagedPurchaseRequestHash;
use App\Http\Middleware\MobileApiBoundary;
use App\Models\Company;
use App\Models\MobileDevice;
use App\Models\Purchase;
use App\Models\User;
use App\Models\VendorPayment;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class LegacyPurchaseRecoveryController
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->attributes->get('mobile_user');
        /** @var Company $company */
        $company = $request->attributes->get('mobile_company');
        /** @var MobileDevice $device */
        $device = $request->attributes->get('mobile_device');
        if (! $actor->hasPermissionTo('purchasing.purchase.view') || ! $actor->hasPermissionTo('purchasing.cost.view')) {
            return MobileApiBoundary::buildErrorResponse(code: 'FORBIDDEN', message: 'Action is unauthorized.', status: 403);
        }

        $unknown = response()->json(['status' => 'inconclusive']);
        // Preserve the retained strings and ordering without input trimming or query merging.
        $body = json_decode($request->getContent());
        $key = $body->idempotency_key ?? null;
        $lines = $body->lines ?? null;
        if ($request->query->count() || ! is_string($key) || ! str_starts_with($key, 'purch-')
            || ! is_array($lines) || ! $lines || count((array) $body) !== 2) {
            return $unknown;
        }
        foreach ($lines as $line) {
            if (! is_object($line) || array_keys((array) $line) !== ['product_id', 'quantity', 'unit_cost_ils']
                || ! is_string($line->product_id) || ! is_string($line->quantity) || ! is_string($line->unit_cost_ils)) {
                return $unknown;
            }
        }

        $bill = Purchase::where('company_id', $company->id)->where('created_by', $actor->id)
            ->where('posted_by', $actor->id)->where('is_staged', true)->whereNotNull('posting_batch_id')
            ->where('idempotency_key', $key)->first();
        if (! $bill || $bill->idempotency_key !== $key || ! $bill->posted_at) {
            return $unknown;
        }
        $supplier = $bill->vendor()->where('company_id', $company->id)->value('public_id');
        $paid = $this->originalPayment($bill, $key, $actor);
        if (! $supplier || $paid === null) {
            return $unknown;
        }

        // Frozen pre-account-binding format. Never use this digest to authorize a write.
        $digest = StagedPurchaseRequestHash::digest(
            (int) $actor->id, (string) $device->device_id, (string) $supplier, null, $paid, $lines,
        );
        if (! hash_equals((string) $bill->request_hash, $digest)) {
            return $unknown;
        }

        $snapshot = $bill->getAttribute('response_snapshot');
        $expected = [
            'id' => (string) $bill->public_id,
            'bill_number' => (string) $bill->vendor_invoice_number,
            'status' => Purchase::STATUS_POSTED,
            'total_ils' => (string) BigDecimal::of($bill->grand_total_currency)->toScale(2, RoundingMode::HALF_UP),
            'posted_at' => $bill->posted_at->format('Y-m-d\TH:i:s\Z'),
        ];
        if (! is_array($snapshot) || count($snapshot) !== count($expected)) {
            return $unknown;
        }
        foreach ($expected as $field => $value) {
            if (($snapshot[$field] ?? null) !== $value) {
                return $unknown;
            }
        }

        return response()->json($snapshot);
    }

    private function originalPayment(Purchase $bill, string $key, User $actor): ?string
    {
        $payment = VendorPayment::where('company_id', $bill->company_id)->where('idempotency_key', $key.'-pay')->first();
        if (! $payment) {
            return '0.000000'; // Only accepted if the original digest proves credit.
        }
        if ($payment->idempotency_key !== $key.'-pay' || $payment->vendor_id !== $bill->vendor_id
            || $payment->created_by !== $actor->id || $payment->posted_by !== $actor->id
            || ! $payment->posting_batch_id || ! $payment->posted_at || $payment->payment_method !== 'cash'
            || $payment->currency_code !== $bill->currency_code) {
            return null;
        }
        $initial = $payment->allocations()->where('company_id', $bill->company_id)
            ->whereNull('application_event_id')->limit(2)->get();
        $allocation = $initial->first();
        if ($initial->count() !== 1 || ! $allocation || $allocation->purchase_id !== $bill->id) {
            return null;
        }
        $amount = BigDecimal::of($allocation->allocated_amount);

        return $amount->isPositive() && $amount->isEqualTo($allocation->payment_currency_amount)
            && $amount->isEqualTo($payment->amount) ? (string) $amount->toScale(6) : null;
    }
}
