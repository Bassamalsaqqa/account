<?php

declare(strict_types=1);

namespace Tests\Feature\Phase8;

use App\Application\Reporting\Exceptions\ReportingException;
use App\Application\Reporting\Presentation\ReportRegistry;
use App\Application\Reporting\Support\PostedPurchaseLines;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\DisposableMariaDbSchema;

final class PurchaseCsvSnapshotTest extends TradeTestCase
{
    // Commit the fixtures in a separate disposable schema so CSV owns the snapshot.
    public function refreshDatabase(): void
    {
        $schema = DisposableMariaDbSchema::create();
        $this->beforeApplicationDestroyed(fn () => $schema->drop());
        $schema->migrate();
        $schema->switchLaravelConnection();
    }

    public function test_only_one_validation_per_owned_export_snapshot(): void
    {
        $free = $this->createAndPostPurchase(['lines' => array_fill(0, 51, [
            'product_id' => $this->product->id, 'quantity' => '1', 'unit_cost' => '0',
        ])]);
        $paid = $this->createAndPostPurchase(['lines' => array_fill(0, 50, [
            'product_id' => $this->product->id, 'quantity' => '1', 'unit_cost' => '2',
        ])]);
        $this->assertNull($free->posting_batch_id);
        $key = 'purchases.price-history';
        $url = route('reports.export', ['reportKey' => $key]);
        $timeout = DB::scalar('SELECT @@session.max_statement_time');
        $scans = $batches = 0;
        DB::listen(static function (QueryExecuted $event) use (&$scans, &$batches): void {
            if (str_contains($event->sql, 'select distinct `p`.`id` from `purchase_lines` as `pl`')) {
                $scans++;
            }
            if (str_contains($event->sql, 'from `purchases`') && str_contains($event->sql, '`grand_total_currency` = ?')) {
                $batches++;
            }
        });

        foreach ([1, 2] as $expected) {
            $csv = $this->get($url)->assertOk()->streamedContent();
            $this->assertSame(51, substr_count($csv, $free->purchase_number));
            $this->assertSame(50, substr_count($csv, $paid->purchase_number));
            $this->assertSame([$expected, $expected], [$scans, $batches]);
            $this->assertSame(0, DB::transactionLevel());
        }

        DB::transaction(function () use ($key): void {
            foreach ([1, 2] as $page) {
                app(ReportRegistry::class)->execute($this->company, $key, ['page' => $page]);
            }
        });
        $this->assertSame([4, 4], [$scans, $batches]);

        $registry = app(ReportRegistry::class);
        $snapshot = PostedPurchaseLines::beginCsvSnapshot();
        try {
            $registry->executeForCsv($this->company, $key, [], $snapshot);
            $registry->executeForCsv($this->company, $key, ['vendor_id' => $this->vendor->id], $snapshot);
            $this->assertSame([6, 6], [$scans, $batches]);
        } finally {
            DB::rollBack();
        }

        DB::table('purchases')->where('id', $free->id)->update(['grand_total_currency' => '1']);
        $this->get($url)->assertUnprocessable()->assertHeaderMissing('Content-Disposition');
        $this->assertSame([7, 7], [$scans, $batches]);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($timeout, DB::scalar('SELECT @@session.max_statement_time'));

        $this->expectException(ReportingException::class);
        $this->expectExceptionMessage('CSV snapshot changed.');
        DB::transaction(fn () => $registry->executeForCsv($this->company, $key, ['vendor_id' => $this->vendor->id], $snapshot));
    }
}
