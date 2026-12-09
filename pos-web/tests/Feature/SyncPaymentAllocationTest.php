<?php

use App\Models\Sale;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->store = makeStore('Outlet Tender');
    $this->owner = makeMember($this->store, 'owner');
    Sanctum::actingAs($this->owner);
});

function tenderSalePayload(array $overrides = []): array
{
    return openBillPayload(array_merge([
        'id' => (string) Str::uuid(),
        'number' => 'POS-TENDER-'.Str::random(8),
        'status' => 'completed',
        'payment_method' => 'mixed',
        'subtotal' => 18000,
        'total' => 18000,
        'paid' => 20000,
        'change_due' => 2000,
        'payment_allocations' => [
            ['method' => 'cash', 'amount' => 7000],
            ['method' => 'qris', 'amount' => 13000],
        ],
        'sold_at' => ms(200),
        'updated_at' => ms(200),
    ], $overrides));
}

it('stores, pulls, and computes net values for a split tender', function (): void {
    $payload = tenderSalePayload();
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('sales', 'insert', $payload, 'obx-tender-sale')],
    ])->assertOk()->assertJsonPath('rejected', []);

    $sale = Sale::query()->findOrFail($payload['id']);
    expect($sale->payment_allocations)->toBe($payload['payment_allocations'])
        ->and($sale->netCashTender())->toBe(5000)
        ->and($sale->tenderBreakdown())->toBe(['cash' => 5000, 'qris' => 13000]);

    $pulled = $this->getJson('/api/v1/sync/pull?entity=sales&since=0')->assertOk();
    expect($pulled->json('changes.0.payment_allocations'))->toBe($payload['payment_allocations']);
});

it('rejects allocations that do not reconcile with tender, change, or method', function (): void {
    $invalid = [
        tenderSalePayload(['payment_allocations' => [
            ['method' => 'cash', 'amount' => 7000], ['method' => 'qris', 'amount' => 12000],
        ]]),
        tenderSalePayload(['change_due' => 8000]),
        tenderSalePayload(['payment_method' => 'cash']),
        tenderSalePayload(['payment_allocations' => [
            ['method' => 'cash', 'amount' => 1000], ['method' => 'qris', 'amount' => 19000],
        ]]),
    ];

    foreach ($invalid as $index => $payload) {
        $payload['id'] = 'sale-tender-invalid-'.$index;
        $response = $this->postJson('/api/v1/sync/push', [
            'changes' => [envelope('sales', 'insert', $payload, 'obx-tender-invalid-'.$index)],
        ])->assertOk();

        expect($response->json('rejected'))->toContain([
            'id' => 'obx-tender-invalid-'.$index,
            'reason' => 'invalid_payload',
        ]);
        $this->assertDatabaseMissing('sales', ['id' => $payload['id']]);
    }
});

it('keeps legacy single-method sales valid without allocations', function (): void {
    $payload = tenderSalePayload([
        'id' => 'sale-tender-legacy',
        'payment_method' => 'cash',
        'paid' => 20000,
        'payment_allocations' => null,
    ]);
    unset($payload['payment_allocations']);

    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('sales', 'insert', $payload, 'obx-tender-legacy')],
    ])->assertOk()->assertJsonPath('rejected', []);

    $sale = Sale::query()->findOrFail($payload['id']);
    expect($sale->payment_allocations)->toBeNull()
        ->and($sale->netCashTender())->toBe(18000)
        ->and($sale->tenderBreakdown())->toBe(['cash' => 18000]);
});

it('does not read a mixed-tender row across tenant store scope', function (): void {
    $otherStore = makeStore('Outlet Tender Lain');
    $otherOwner = makeMember($otherStore, 'owner');
    $payload = tenderSalePayload(['id' => 'sale-tender-foreign']);
    $this->actingAs($otherOwner);
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('sales', 'insert', $payload, 'obx-tender-foreign')],
    ])->assertOk()->assertJsonPath('rejected', []);

    $this->actingAs($this->owner);
    $this->getJson('/api/v1/sync/pull?entity=sales&since=0')->assertOk()
        ->assertJsonMissingPath('changes.0.payment_allocations');
});

it('includes mixed tender in method filters, payment reports and flat CSV exports', function (): void {
    $payload = tenderSalePayload(['id' => 'sale-mixed-report']);
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('sales', 'insert', $payload, 'obx-mixed-report')],
    ])->assertOk()->assertJsonPath('rejected', []);

    $date = \App\Support\DisplayTime::toLocal((int) $payload['sold_at'])->format('Y-m-d');
    $this->actingAs($this->owner)->get(route('sales.index', [
        'method' => 'qris', 'from' => $date, 'to' => $date,
    ]))->assertOk()->assertInertia(fn ($page) => $page
        ->where('sales.data.0.id', 'sale-mixed-report')
        ->where('payment_methods', fn ($methods) => collect($methods)->contains('cash')
            && collect($methods)->contains('qris')));
    $this->get(route('reports.index', [
        'preset' => 'custom', 'from' => $date, 'to' => $date,
    ]))->assertOk()->assertInertia(fn ($page) => $page
        ->where('payment_mix.total', 18000)
        ->where('payment_mix.rows.0.method', 'qris')
        ->where('payment_mix.rows.0.revenue', 13000));

    $response = $this->get(route('io.export', [
        'dataset' => 'transaksi', 'format' => 'csv',
        'preset' => 'custom', 'from' => $date, 'to' => $date,
    ]))->assertOk();
    $lines = preg_split('/\r?\n/', trim($response->streamedContent()));
    expect($lines)->toHaveCount(2);
    $headers = str_getcsv(ltrim($lines[0], "\xef\xbb\xbf"));
    $values = str_getcsv($lines[1]);
    expect(count($headers))->toBe(count($values))
        ->and($headers)->toContain('alokasi_bayar')
        ->and($values[array_search('alokasi_bayar', $headers, true)])->toContain('cash: 5000', 'qris: 13000');
});
