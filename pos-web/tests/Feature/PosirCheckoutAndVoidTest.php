<?php

use App\Models\Sale;
use App\Models\SaleVoid;
use App\Models\Store;
use App\Models\User;
use App\Support\StoreContext;
use Illuminate\Support\Str;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->store = makeStore('Outlet POSIR');
    $this->owner = makeMember($this->store, 'owner');
    $this->store->forceFill(['owner_id' => $this->owner->id])->save();
    $this->cashier = makeMember($this->store, 'cashier');
});

function completedPosSale(
    Store $store,
    User $cashier,
    string $id = 'sale-posir-void',
    string $paymentMethod = 'cash',
    ?string $sessionId = null,
): Sale
{
    StoreContext::set($store);
    $sale = new Sale;
    $sale->forceFill([
        'session_id' => $sessionId,
        'number' => 'POS-VOID-'.strtoupper(substr(preg_replace('/[^a-z0-9]/i', '', $id), 0, 18)),
        'subtotal' => 18000,
        'discount' => 0,
        'tax' => 0,
        'total' => 18000,
        'paid' => 18000,
        'change_due' => 0,
        'payment_method' => $paymentMethod,
        'status' => 'completed',
        'open_bill_label' => null,
        'customer_name' => 'Pelanggan Uji',
        'opened_at' => null,
        'origin_device_id' => null,
        'sold_at' => ms(100),
        'created_at' => ms(100),
        'updated_at' => ms(100),
        'deleted_at' => null,
        'created_by_user_id' => $cashier->id,
    ]);
    $sale->id = $id;
    $sale->origin_device = 'cashier-device-posir';
    $sale->save();
    StoreContext::clear();

    return $sale;
}

it('promotes a manual line to the catalog only when its paid sale ledger is accepted', function (): void {
    $this->actingAs($this->cashier);
    $productId = (string) Str::uuid();
    $saleId = (string) Str::uuid();
    $sale = array_merge(openBillPayload([
        'id' => $saleId,
        'number' => 'POS-MANUAL-001',
        'status' => 'completed',
        'paid' => 18000,
        'origin_device_id' => null,
        'sold_at' => ms(100),
        'customer_name' => 'Pelanggan Roti',
    ]));
    $item = [
        'id' => (string) Str::uuid(), 'sale_id' => $saleId, 'product_id' => $productId,
        'name_snapshot' => 'Nasi Goreng Putih', 'price_snapshot' => 18000,
        'qty' => 1, 'discount' => 0, 'line_total' => 18000, 'origin' => 'manual',
        'modifiers_snapshot' => [], 'modifier_total_snapshot' => 0,
        'created_at' => ms(100), 'updated_at' => ms(100), 'deleted_at' => null,
    ];
    $ledger = [
        'id' => (string) Str::uuid(), 'category_id' => null, 'session_id' => null,
        'direction' => 'debit', 'amount' => 18000, 'source' => 'sale',
        'source_ref' => $saleId, 'note' => 'Penjualan POS-MANUAL-001',
        'occurred_at' => ms(100), 'created_at' => ms(100), 'updated_at' => ms(100),
    ];

    $pending = $this->postJson('/api/v1/sync/push', [
        'changes' => [
            envelope('sales', 'insert', $sale, 'obx-manual-sale'),
            envelope('sale_items', 'insert', $item, 'obx-manual-item'),
        ],
    ], ['X-Device-Id' => 'cashier-device-manual'])->assertOk();
    expect($pending->json('rejected'))->toBe([]);
    $this->assertDatabaseMissing('products', ['id' => $productId]);

    $response = $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('cashflow_entries', 'insert', $ledger, 'obx-manual-ledger')],
    ], ['X-Device-Id' => 'cashier-device-manual'])->assertOk();

    expect($response->json('rejected'))->toBe([]);
    $this->assertDatabaseHas('products', [
        'id' => $productId, 'store_id' => $this->store->id,
        'name' => 'Nasi Goreng Putih', 'price' => 18000, 'track_stock' => 0,
    ]);
    $this->assertDatabaseHas('sale_items', ['id' => $item['id'], 'origin' => 'manual']);
    $this->assertDatabaseHas('sales', ['id' => $saleId, 'customer_name' => 'Pelanggan Roti']);
});

it('matches a manual item to an existing catalog item case-insensitively without duplicate product', function (): void {
    $product = webProduct($this->store, $this->owner, ['name' => 'Kopi Susu', 'price' => 18000]);
    $this->actingAs($this->cashier);
    $saleId = (string) Str::uuid();
    $saleNumber = 'POS-MANUAL-CASE-001';
    $sale = openBillPayload([
        'id' => $saleId, 'number' => $saleNumber, 'status' => 'completed',
        'paid' => 18000, 'origin_device_id' => null, 'sold_at' => ms(100),
        'customer_name' => null,
    ]);
    $item = [
        'id' => (string) Str::uuid(), 'sale_id' => $saleId, 'product_id' => $product->id,
        'name_snapshot' => 'kopi susu', 'price_snapshot' => 18000,
        'qty' => 1, 'discount' => 0, 'line_total' => 18000, 'origin' => 'manual',
        'modifiers_snapshot' => [], 'modifier_total_snapshot' => 0,
        'created_at' => ms(100), 'updated_at' => ms(100), 'deleted_at' => null,
    ];
    $ledger = [
        'id' => (string) Str::uuid(), 'category_id' => null, 'session_id' => null,
        'direction' => 'debit', 'amount' => 18000, 'source' => 'sale',
        'source_ref' => $saleId, 'note' => "Penjualan {$saleNumber}",
        'occurred_at' => ms(100), 'created_at' => ms(100), 'updated_at' => ms(100),
    ];

    $this->postJson('/api/v1/sync/push', [
        'changes' => [
            envelope('sales', 'insert', $sale, 'obx-manual-case-sale'),
            envelope('sale_items', 'insert', $item, 'obx-manual-case-item'),
            envelope('cashflow_entries', 'insert', $ledger, 'obx-manual-case-ledger'),
        ],
    ], ['X-Device-Id' => 'cashier-device-case'])->assertOk()->assertJsonPath('rejected', []);

    $this->assertDatabaseCount('products', 1);
    $this->assertDatabaseHas('products', ['id' => $product->id, 'name' => 'Kopi Susu']);
});

it('does not allow a cashier to publish a product without a paid manual sale', function (): void {
    $this->actingAs($this->cashier);
    $productId = (string) Str::uuid();
    $response = $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('products', 'insert', productPayload([
            'id' => $productId, 'name' => 'Produk palsu kasir', 'price' => 1,
        ]), 'obx-forged-cashier-product')],
    ], ['X-Device-Id' => 'cashier-device-forged'])->assertOk();

    expect($response->json('rejected'))->toContain([
        'id' => 'obx-forged-cashier-product', 'reason' => 'forbidden_entity',
    ]);
    $this->assertDatabaseMissing('products', ['id' => $productId]);
});

it('lets cashier request owner approval and keeps reason and approver in immutable void audit', function (): void {
    $sale = completedPosSale($this->store, $this->cashier);
    Sanctum::actingAs($this->cashier);
    $request = $this->postJson('/api/v1/sales/'.$sale->id.'/void-approval-requests', [
        'reason' => 'Pesanan salah dibuat', 'cash_returned_amount' => 5000, 'idempotency_key' => (string) Str::uuid(),
    ])->assertCreated()->assertJsonPath('status', 'pending');
    $requestId = $request->json('id');

    $this->getJson('/api/v1/sales/void-approval-requests/'.$requestId)
        ->assertOk()->assertJsonPath('requester_name_snapshot', $this->cashier->name);
    $this->getJson('/api/v1/sales/void-approval-requests')
        ->assertForbidden();

    Sanctum::actingAs($this->owner);
    $this->getJson('/api/v1/sales/void-approval-requests?status=pending')
        ->assertOk()->assertJsonPath('requests.0.id', $requestId);
    $approved = $this->postJson('/api/v1/sales/void-approval-requests/'.$requestId.'/approve')
        ->assertCreated()->assertJsonPath('request.status', 'approved')
        ->assertJsonPath('void.void.approval_method', 'owner_confirmation')
        ->assertJsonPath('void.void.reason', 'Pesanan salah dibuat')
        ->assertJsonPath('void.void.cash_returned_amount', 5000);

    $this->assertDatabaseHas('sales', ['id' => $sale->id, 'status' => 'void']);
    $this->assertDatabaseHas('sale_voids', [
        'sale_id' => $sale->id, 'actor_user_id' => $this->cashier->id,
        'approved_by_user_id' => $this->owner->id,
        'approval_method' => 'owner_confirmation', 'reason' => 'Pesanan salah dibuat',
        'cash_returned_amount' => 5000,
    ]);
    $this->assertDatabaseHas('sale_void_approval_requests', [
        'id' => $requestId, 'status' => 'approved', 'void_id' => $approved->json('void.void.id'),
    ]);
});

it('allows cashier owner-password approval but rejects self-asserted owner confirmation', function (): void {
    $sale = completedPosSale($this->store, $this->cashier, 'sale-password-void');
    Sanctum::actingAs($this->cashier);

    $this->postJson('/api/v1/sales/'.$sale->id.'/voids', [
        'reason' => 'Pembayaran keliru', 'approval_method' => 'owner_confirmation',
    ])->assertForbidden();

    $this->postJson('/api/v1/sales/'.$sale->id.'/voids', [
        'reason' => 'Pembayaran keliru',
        'approval_method' => 'owner_password',
        'owner_password' => 'password',
        'cash_returned_amount' => 18000,
    ])->assertCreated()->assertJsonPath('status', 'void')
        ->assertJsonPath('void.approval_method', 'owner_password')
        ->assertJsonPath('void.cash_returned_amount', 18000);
    $this->assertDatabaseHas('cashflow_entries', [
        'source' => 'sale', 'source_ref' => $sale->id, 'direction' => 'credit', 'amount' => 18000,
    ]);
    $this->assertDatabaseHas('sale_voids', [
        'sale_id' => $sale->id,
        'approved_by_user_id' => $this->owner->id,
        'approval_method' => 'owner_password',
    ]);
});

it('does not record a payout for noncash or mixed Void and rejects a cash return request', function (): void {
    foreach (['qris', 'transfer', 'edc', 'mixed'] as $method) {
        $sale = completedPosSale($this->store, $this->cashier, 'sale-no-cash-'.$method, $method);
        Sanctum::actingAs($this->owner);

        $this->postJson('/api/v1/sales/'.$sale->id.'/voids', [
            'reason' => 'Pesanan dibatalkan',
            'approval_method' => 'owner_confirmation',
            'cash_returned_amount' => 1,
        ])->assertUnprocessable();

        $this->postJson('/api/v1/sales/'.$sale->id.'/voids', [
            'reason' => 'Pesanan dibatalkan',
            'approval_method' => 'owner_confirmation',
        ])->assertCreated()->assertJsonPath('void.cash_returned_amount', 0);

        $this->assertDatabaseMissing('cashflow_entries', [
            'source' => 'sale', 'source_ref' => $sale->id, 'direction' => 'credit',
        ]);
    }
});

it('caps a mixed-payment Void return to net cash allocated after change', function (): void {
    $sale = completedPosSale($this->store, $this->cashier, 'sale-mixed-cash-return', 'mixed');
    $sale->forceFill([
        'paid' => 20000,
        'change_due' => 2000,
        'payment_allocations' => [
            ['method' => 'cash', 'amount' => 7000],
            ['method' => 'qris', 'amount' => 13000],
        ],
    ])->save();
    Sanctum::actingAs($this->owner);

    $this->postJson('/api/v1/sales/'.$sale->id.'/voids', [
        'reason' => 'Pesanan batal sebagian',
        'approval_method' => 'owner_confirmation',
        'cash_returned_amount' => 5001,
    ])->assertUnprocessable();

    $this->postJson('/api/v1/sales/'.$sale->id.'/voids', [
        'reason' => 'Pesanan batal sebagian',
        'approval_method' => 'owner_confirmation',
        'cash_returned_amount' => 5000,
    ])->assertCreated()->assertJsonPath('void.cash_returned_amount', 5000);
});

it('subtracts only explicitly returned cash from the open session close snapshot', function (): void {
    $sessionId = (string) Str::uuid();
    $openedAt = now()->subHour()->getTimestampMs();
    $session = new \App\Models\CashierSession;
    $session->forceFill([
        'id' => $sessionId,
        'store_id' => $this->store->id,
        'opened_at' => $openedAt,
        'closed_at' => null,
        'opening_cash' => 10000,
        'expected_cash' => 0,
        'counted_cash' => null,
        'difference' => null,
        'status' => 'open',
        'opened_by' => $this->cashier->name,
        'note' => null,
        'created_at' => $openedAt,
        'updated_at' => $openedAt,
        'deleted_at' => null,
        'created_by_user_id' => $this->cashier->id,
    ]);
    $session->origin_device = 'cashier-device-close-void';
    $session->save();
    $sale = completedPosSale($this->store, $this->cashier, 'sale-session-void', 'cash', $sessionId);
    $this->actingAs($this->owner);
    $this->postJson('/api/v1/sales/'.$sale->id.'/voids', [
        'reason' => 'Uang tunai dikembalikan sebagian',
        'approval_method' => 'owner_confirmation',
        'cash_returned_amount' => 5000,
    ])->assertCreated();

    Sanctum::actingAs($this->cashier);
    $device = 'cashier-device-close-void';
    $closedAt = now()->getTimestampMs();
    $closePayload = [
        'id' => $sessionId,
        'opened_at' => $openedAt,
        'closed_at' => $closedAt,
        'opening_cash' => 10000,
        'expected_cash' => 23000,
        'counted_cash' => 23000,
        'difference' => 0,
        'status' => 'closed',
        'opened_by' => $this->cashier->name,
        'note' => null,
        'created_at' => $openedAt,
        'updated_at' => $closedAt,
        'deleted_at' => null,
    ];
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('cashier_sessions', 'update', $closePayload, 'obx-close-void-session')],
    ], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);
    $this->assertDatabaseHas('cashier_sessions', [
        'id' => $sessionId, 'status' => 'closed', 'expected_cash' => 23000,
    ]);
});

it('closes a mixed-payment session using net cash after change and preserves noncash tender', function (): void {
    $sessionId = (string) Str::uuid();
    $openedAt = now()->subHour()->getTimestampMs();
    $session = new \App\Models\CashierSession;
    $session->forceFill([
        'id' => $sessionId, 'store_id' => $this->store->id,
        'opened_at' => $openedAt, 'closed_at' => null,
        'opening_cash' => 10000, 'expected_cash' => 0,
        'counted_cash' => null, 'difference' => null,
        'status' => 'open', 'opened_by' => $this->cashier->name,
        'note' => null, 'created_at' => $openedAt,
        'updated_at' => $openedAt, 'deleted_at' => null,
        'created_by_user_id' => $this->cashier->id,
    ]);
    $session->origin_device = 'cashier-device-mixed-close';
    $session->save();

    $sale = completedPosSale($this->store, $this->cashier, 'sale-mixed-close', 'mixed', $sessionId);
    $sale->forceFill([
        'paid' => 20000, 'change_due' => 2000,
        'payment_allocations' => [
            ['method' => 'cash', 'amount' => 7000],
            ['method' => 'qris', 'amount' => 13000],
        ],
    ])->save();

    Sanctum::actingAs($this->cashier);
    $closedAt = now()->getTimestampMs();
    $response = $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('cashier_sessions', 'update', [
            'id' => $sessionId, 'opened_at' => $openedAt, 'closed_at' => $closedAt,
            'opening_cash' => 10000, 'expected_cash' => 15000,
            'counted_cash' => 15000, 'difference' => 0,
            'status' => 'closed', 'opened_by' => $this->cashier->name,
            'note' => null, 'created_at' => $openedAt,
            'updated_at' => $closedAt, 'deleted_at' => null,
        ], 'obx-mixed-close')],
    ], ['X-Device-Id' => 'cashier-device-mixed-close'])->assertOk();

    expect($response->json('rejected'))->toBe([]);
    $this->assertDatabaseHas('cashier_sessions', [
        'id' => $sessionId, 'status' => 'closed', 'expected_cash' => 15000,
    ]);
});

it('records a cash return after close as a report correction without rewriting the session snapshot', function (): void {
    $sessionId = (string) Str::uuid();
    $openedAt = now()->subHours(2)->getTimestampMs();
    $closedAt = now()->subMinute()->getTimestampMs();
    $session = new \App\Models\CashierSession;
    $session->forceFill([
        'id' => $sessionId,
        'store_id' => $this->store->id,
        'opened_at' => $openedAt,
        'closed_at' => $closedAt,
        'opening_cash' => 10000,
        'expected_cash' => 28000,
        'counted_cash' => 28000,
        'difference' => 0,
        'status' => 'closed',
        'opened_by' => $this->cashier->name,
        'note' => null,
        'created_at' => $openedAt,
        'updated_at' => $closedAt,
        'deleted_at' => null,
        'created_by_user_id' => $this->cashier->id,
    ]);
    $session->origin_device = 'cashier-device-postclose-void';
    $session->save();
    $sale = completedPosSale($this->store, $this->cashier, 'sale-postclose-void', 'cash', $sessionId);

    Sanctum::actingAs($this->owner);
    $this->postJson('/api/v1/sales/'.$sale->id.'/voids', [
        'reason' => 'Pelanggan menerima pengembalian setelah tutup',
        'approval_method' => 'owner_confirmation',
        'cash_returned_amount' => 5000,
    ])->assertCreated();

    $this->getJson('/api/v1/cashier-sessions/'.$sessionId.'/report')
        ->assertOk()
        ->assertJsonPath('session.expected_cash', 28000)
        ->assertJsonPath('cash_returned_total', 5000)
        ->assertJsonPath('post_close_void_corrections.0.cash_returned_amount', 5000);
    $this->assertDatabaseHas('cashier_sessions', [
        'id' => $sessionId, 'expected_cash' => 28000, 'counted_cash' => 28000,
    ]);
});

it('syncs receipt settings per outlet and denies cashier mutation', function (): void {
    Storage::fake('public');
    Sanctum::actingAs($this->owner);
    $this->getJson('/api/v1/pos/settings')->assertOk()
        ->assertJsonPath('store_id', $this->store->id)
        ->assertJsonPath('receipt_settings.show_customer_name', true)
        ->assertJsonPath('receipt_settings.show_store_name', true)
        ->assertJsonPath('receipt_settings.compact', false);

    $response = $this->post('/api/v1/pos/settings', [
        'receipt_settings' => [
            'show_customer_name' => false,
            'show_store_name' => false,
            'compact' => true,
            'one_line' => true,
            'header_text' => 'Terima kasih',
        ],
        'qris_payload' => '000201010212',
        'qris_image' => UploadedFile::fake()->image('qris.png', 400, 400),
        'receipt_logo' => UploadedFile::fake()->image('receipt.png', 400, 200),
    ], ['Accept' => 'application/json'])->assertOk();
    $response->assertJsonPath('receipt_settings.show_customer_name', false)
        ->assertJsonPath('receipt_settings.show_store_name', false)
        ->assertJsonPath('receipt_settings.compact', true)
        ->assertJsonPath('receipt_settings.one_line', true)
        ->assertJsonPath('qris_payload', '000201010212');
    expect($response->json('receipt_logo_url'))->toContain('?v=')
        ->and($response->json('qris_image_url'))->toContain('?v=');
    $settings = \App\Models\StorePosSettings::query()->findOrFail($this->store->id);
    Storage::disk('public')->assertExists($settings->receipt_logo_path);
    Storage::disk('public')->assertExists($settings->qris_image_path);

    Sanctum::actingAs($this->cashier);
    $this->getJson('/api/v1/pos/settings')->assertOk()
        ->assertJsonPath('qris_payload', '000201010212')
        ->assertJsonPath('qris_image_url', $response->json('qris_image_url'))
        ->assertJsonPath('receipt_logo_url', $response->json('receipt_logo_url'))
        ->assertJsonPath('receipt_settings.show_customer_name', false)
        ->assertJsonPath('receipt_settings.show_store_name', false)
        ->assertJsonPath('receipt_settings.compact', true)
        ->assertJsonPath('receipt_settings.one_line', true)
        ->assertJsonPath('receipt_settings.header_text', 'Terima kasih');
    $this->postJson('/api/v1/pos/settings', ['qris_payload' => 'tamper'])->assertForbidden();
});

it('persists outlet checkout settings and serves only active in-window vouchers to Android', function (): void {
    $now = now()->getTimestampMs();
    Sanctum::actingAs($this->owner);
    $settings = [
        'tax_enabled' => true, 'tax_type' => 'pb1', 'tax_rate_bps' => 1000,
        'rounding_enabled' => true, 'rounding_unit' => 10, 'rounding_mode' => 'up',
        'payment_methods' => ['cash' => true, 'qris' => false, 'transfer' => true, 'edc' => false],
    ];
    $this->postJson('/api/v1/pos/settings', ['checkout_settings' => $settings])->assertOk()
        ->assertJsonPath('checkout_settings.tax_type', 'pb1')
        ->assertJsonPath('checkout_settings.tax_rate_bps', 1000)
        ->assertJsonPath('checkout_settings.payment_methods.qris', false);

    \App\Models\DiscountVoucher::query()->create([
        'id' => (string) Str::uuid(), 'store_id' => $this->store->id,
        'code' => 'LIVE', 'name' => 'Voucher Aktif', 'discount_type' => 'amount',
        'discount_value' => 1000, 'min_subtotal' => 0, 'active' => true,
        'starts_at' => $now - 1000, 'ends_at' => $now + 60000,
    ]);
    foreach ([
        ['code' => 'FUTURE', 'starts_at' => $now + 60000, 'ends_at' => $now + 120000, 'active' => true],
        ['code' => 'EXPIRED', 'starts_at' => $now - 120000, 'ends_at' => $now - 60000, 'active' => true],
        ['code' => 'DISABLED', 'starts_at' => null, 'ends_at' => null, 'active' => false],
    ] as $row) {
        \App\Models\DiscountVoucher::query()->create(array_merge([
            'id' => (string) Str::uuid(), 'store_id' => $this->store->id,
            'name' => $row['code'], 'discount_type' => 'amount', 'discount_value' => 500,
            'min_subtotal' => 0,
        ], $row));
    }
    $otherStore = makeStore('Toko Voucher Lain');
    \App\Models\DiscountVoucher::query()->create([
        'id' => (string) Str::uuid(), 'store_id' => $otherStore->id, 'code' => 'OTHER', 'name' => 'Voucher Toko Lain',
        'discount_type' => 'amount', 'discount_value' => 200, 'min_subtotal' => 0, 'active' => true,
        'starts_at' => $now - 1000, 'ends_at' => $now + 60000,
    ]);

    $this->getJson('/api/v1/pos/settings')->assertOk()
        ->assertJsonPath('checkout_settings.tax_type', 'pb1')
        ->assertJsonPath('active_vouchers.0.code', 'LIVE')
        ->assertJsonCount(1, 'active_vouchers');

    Sanctum::actingAs($this->cashier);
    $this->postJson('/api/v1/pos/settings', ['checkout_settings' => ['tax_enabled' => false]])->assertForbidden();
});
