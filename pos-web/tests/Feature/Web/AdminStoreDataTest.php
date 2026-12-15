<?php

use App\Http\Controllers\Web\Admin\AdminStoreDataController;
use App\Models\Store;
use App\Support\DisplayTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function storeDataSale(Store $store, string $number, int $total, string $status = 'completed', ?string $allocations = null): void
{
    DB::table('sales')->insert([
        'id' => (string) Str::uuid(),
        'store_id' => $store->id,
        'number' => $number,
        'subtotal' => $total,
        'discount' => 0,
        'tax' => 0,
        'total' => $total,
        'paid' => $total,
        'change_due' => 0,
        'payment_method' => 'cash',
        'payment_allocations' => $allocations,
        'status' => $status,
        'opened_at' => DisplayTime::startOfDayMs('2026-12-15') + 3600000,
        'sold_at' => $status === 'open' ? null : DisplayTime::startOfDayMs('2026-12-15') + 3600000,
        'open_bill_label' => $status === 'open' ? $number : null,
        'created_at' => ms(),
        'updated_at' => ms(),
        'deleted_at' => null,
        'sync_version' => 1,
    ]);
}

it('returns report details scoped only to the route target store', function () {
    $target = makeStore('Toko Target');
    $other = makeStore('Toko Lain');
    storeDataSale($target, 'TARGET-1', 42000, 'completed', json_encode([
        ['method' => 'cash', 'amount' => 20000],
        ['method' => 'qris', 'amount' => 22000],
    ]));
    storeDataSale($target, 'TARGET-VOID', 8000, 'void');
    storeDataSale($target, 'TARGET-OPEN', 6000, 'open');
    storeDataSale($other, 'OTHER-SECRET', 99000);
    foreach ([[$target, 'debit', 500], [$target, 'credit', 125], [$other, 'debit', 9000]] as [$cashflowStore, $direction, $amount]) {
        DB::table('cashflow_entries')->insert([
            'id' => (string) Str::uuid(), 'store_id' => $cashflowStore->id,
            'direction' => $direction, 'amount' => $amount, 'source' => 'manual',
            'occurred_at' => DisplayTime::startOfDayMs('2026-12-15') + 7200000,
            'created_at' => ms(), 'updated_at' => ms(), 'sync_version' => 1,
        ]);
    }

    $response = app(AdminStoreDataController::class)->report(
        Request::create('/admin/toko/'.$target->id.'/laporan/data', 'GET', [
            'from' => '2026-12-15', 'to' => '2026-12-15',
        ]),
        $target,
    );
    $body = $response->getData(true);

    expect($body['summary']['sales_count'])->toBe(1)
        ->and($body['summary']['gross_sales'])->toBe(42000)
        ->and($body['summary']['void_count'])->toBe(1)
        ->and($body['summary']['open_count'])->toBe(1)
        ->and($body['summary']['cashflow_income'])->toBe(500)
        ->and($body['summary']['cashflow_expense'])->toBe(125)
        ->and($body['sales']['data'])->toHaveCount(2)
        ->and(collect($body['sales']['data'])->pluck('number')->all())->not->toContain('OTHER-SECRET')
        ->and(collect($body['payment_totals'])->pluck('method')->all())->toContain('cash', 'qris');
});

it('exports only target-store rows in the store data archive', function () {
    $target = makeStore('Toko Target');
    $other = makeStore('Toko Lain');

    DB::table('products')->insert([
        [
            'id' => 'target-product', 'store_id' => $target->id, 'name' => 'Produk Target',
            'price' => 12000, 'cost' => 0, 'track_stock' => 0, 'stock' => 0, 'active' => 1,
            'created_at' => ms(), 'updated_at' => ms(), 'sync_version' => 1,
        ],
        [
            'id' => 'other-product', 'store_id' => $other->id, 'name' => 'Produk Rahasia',
            'price' => 99000, 'cost' => 0, 'track_stock' => 0, 'stock' => 0, 'active' => 1,
            'created_at' => ms(), 'updated_at' => ms(), 'sync_version' => 1,
        ],
    ]);

    $diskName = (string) config('sync.media_disk', 'public');
    Storage::fake($diskName);
    $imageHash = str_repeat('a', 64);
    $imagePath = "media/stores/{$target->id}/{$imageHash}.jpg";
    Storage::disk($diskName)->put($imagePath, 'image-bytes-target');
    DB::table('media')->insert([
        'id' => (string) Str::uuid(), 'store_id' => $target->id, 'mime' => 'image/jpeg',
        'width' => 12, 'height' => 12, 'bytes' => 18, 'hash' => $imageHash,
        'data' => null, 'remote_url' => 'https://example.invalid/remote-image.jpg',
        'created_at' => ms(), 'updated_at' => ms(), 'sync_version' => 1,
    ]);
    DB::table('cashflow_entries')->insert([
        'id' => (string) Str::uuid(), 'store_id' => $target->id, 'direction' => 'debit',
        'amount' => 100, 'source' => 'manual', 'occurred_at' => ms(),
        'created_at' => ms(), 'updated_at' => ms(), 'sync_version' => 1,
    ]);

    $response = app(AdminStoreDataController::class)->exportAll($target);
    $path = $response->getFile()->getPathname();
    $zip = new ZipArchive;

    try {
        expect($zip->open($path))->toBeTrue()
            ->and($zip->locateName('data/products.csv'))->not->toBeFalse();

        $productsCsv = $zip->getFromName('data/products.csv');
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $reportCsv = $zip->getFromName('reports/ringkasan.csv');

        expect($productsCsv)->toContain('Produk Target')
            ->not->toContain('Produk Rahasia')
            ->and($manifest['store']['id'])->toBe($target->id)
            ->and($manifest['datasets']['products']['rows'])->toBe(1)
            ->and($manifest['datasets']['sync_accepted_envelopes']['rows'])->toBe(0)
            ->and($reportCsv)->toContain('arus_kas_masuk,100')
            ->and($manifest['excluded'])->toContain('sale_payment_evidence (foto bukti pembayaran bersifat sensitif; tidak disertakan)')
            ->and($manifest['images'][0]['included'])->toBeTrue()
            ->and($zip->getFromName($manifest['images'][0]['archive']))->toBe('image-bytes-target');
    } finally {
        $zip->close();
        @unlink($path);
    }
});
