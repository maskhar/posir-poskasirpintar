<?php

use App\Models\CashierSession;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->store = makeStore('Toko POS Web');
    $this->owner = makeMember($this->store, 'owner');
    $this->store->forceFill(['owner_id' => $this->owner->id])->save();
    $this->cashier = makeMember($this->store, 'cashier');
});

function openWebPosSession(User $user, int $openingCash = 50000, ?string $cashierName = null): string
{
    $payload = ['opening_cash' => $openingCash, 'confirm_zero_opening' => $openingCash === 0];
    if ($cashierName !== null) $payload['cashier_name'] = $cashierName;
    test()->actingAs($user)->post(route('pos.sessions.open'), $payload)->assertRedirect()->assertSessionDoesntHaveErrors();
    return (string) DB::table('cashier_sessions')->where('created_by_user_id', $user->id)->where('status', 'open')->value('id');
}

it('renders product-specific POS catalog only for current store members with pos permission', function (): void {
    $product = webProduct($this->store, $this->owner, ['name' => 'Roti', 'price' => 12000, 'track_stock' => 0]);
    $this->actingAs($this->owner)->get(route('pos.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Pos/Index')
            ->where('store.id', (string) $this->store->id)
            ->where('store.role', 'owner')
            ->where('active_session', null)
            ->where('products.0.id', $product->id)
            ->has('products.0.modifier_groups'));

    $this->actingAs($this->cashier)->get(route('pos.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('store.role', 'cashier'));

    $outsider = User::factory()->create();
    $this->actingAs($outsider)->get(route('pos.index'))->assertForbidden();
});

it('restricts checkout configuration and voucher management to the outlet owner', function (): void {
    $this->actingAs($this->owner)->get(route('store.checkout-settings.edit'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Store/CheckoutSettings'));
    $this->actingAs($this->cashier)->get(route('store.checkout-settings.edit'))->assertForbidden();
    $this->actingAs($this->cashier)->put(route('store.checkout-settings.update'), [])->assertForbidden();

    $this->actingAs($this->owner)->post(route('store.vouchers.store'), [
        'code' => ' summer10 ', 'name' => 'Promo Musim Panas', 'discount_type' => 'percentage',
        'discount_value' => 10, 'min_subtotal' => 0, 'max_discount' => null,
        'starts_at' => null, 'ends_at' => null, 'active' => true,
    ])->assertRedirect();
    $this->assertDatabaseHas('discount_vouchers', ['store_id' => $this->store->id, 'code' => 'SUMMER10']);
    $this->actingAs($this->cashier)->post(route('store.vouchers.store'), [
        'code' => 'NOPE', 'name' => 'Dilarang', 'discount_type' => 'amount',
        'discount_value' => 1, 'min_subtotal' => 0, 'active' => true,
    ])->assertForbidden();
});

it('keeps an Android-open session out of web checkout and tells cashier to continue on APK', function (): void {
    $deviceSession = CashierSession::query()->create([
        'id' => (string) Str::uuid(),
        'store_id' => $this->store->id,
        'created_by_user_id' => $this->owner->id,
        'opened_by' => 'Pemilik', 'opening_cash' => 10000, 'expected_cash' => 10000,
        'status' => 'open', 'origin_device' => 'android:device-1', 'created_at' => ms(), 'updated_at' => ms(),
        'opened_at' => ms(),
    ]);

    $this->actingAs($this->owner)->get(route('pos.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('active_session', null)
            ->where('device_session_active', true));
    $this->actingAs($this->owner)->post(route('pos.sessions.open'), [
        'opening_cash' => 20000, 'cashier_name' => 'Kasir Web',
    ])->assertSessionHasErrors('opening_cash');

    expect($deviceSession->fresh()->status)->toBe('open');
});

it('opens and closes web sessions with explicit zero confirmation and server cash calculation', function (): void {
    $this->actingAs($this->owner)->post(route('pos.sessions.open'), [
        'opening_cash' => 0, 'cashier_name' => 'Kasir Uji', 'confirm_zero_opening' => false,
    ])->assertSessionHasErrors('opening_cash');

    $sessionId = openWebPosSession($this->owner, 50000, 'Rani');
    $this->assertDatabaseHas('cashier_sessions', [
        'id' => $sessionId, 'store_id' => $this->store->id, 'created_by_user_id' => $this->owner->id,
        'opened_by' => 'Rani', 'opening_cash' => 50000, 'status' => 'open', 'origin_device' => 'web:'.$this->owner->id,
    ]);
    $product = webProduct($this->store, $this->owner, ['name' => 'Kopi', 'price' => 18000, 'track_stock' => 1, 'stock' => 4]);
    $checkout = [
        'cashier_session_id' => $sessionId, 'customer_name' => 'Dewi',
        'items' => [['product_id' => $product->id, 'qty' => 1]],
        'payment_allocations' => [['method' => 'cash', 'amount' => 7000], ['method' => 'qris', 'amount' => 13000]],
        'discount' => 0, 'tax' => 0, 'idempotency_key' => (string) Str::uuid(),
    ];
    $this->actingAs($this->owner)->post(route('pos.checkout'), $checkout)->assertRedirect();
    $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 3]);
    $this->assertDatabaseHas('cashier_sale_stock_movements', ['store_id' => $this->store->id, 'product_id' => $product->id, 'qty' => 1]);
    $sale = Sale::query()->where('session_id', $sessionId)->firstOrFail();
    expect($sale->customer_name)->toBe('Dewi')
        ->and($sale->payment_method)->toBe('mixed')
        ->and($sale->payment_allocations)->toBe([['method' => 'cash', 'amount' => 7000], ['method' => 'qris', 'amount' => 13000]])
        ->and($sale->netCashTender())->toBe(5000);

    $this->actingAs($this->owner)->post(route('pos.sessions.close'), [
        'cashier_session_id' => $sessionId, 'counted_cash' => 55000, 'confirm_close' => true,
    ])->assertRedirect();
    $this->assertDatabaseHas('cashier_sessions', [
        'id' => $sessionId, 'status' => 'closed', 'expected_cash' => 55000, 'counted_cash' => 55000, 'difference' => 0,
    ]);
});

it('calculates web checkout totals from outlet settings and ignores client tax amounts', function (): void {
    $sessionId = openWebPosSession($this->owner, 50000, 'Kasir Uji');
    $product = webProduct($this->store, $this->owner, ['name' => 'Menu Uji Pajak', 'price' => 10000, 'track_stock' => 0]);
    \App\Models\StorePosSettings::query()->updateOrCreate(['store_id' => $this->store->id], [
        'checkout_settings' => [
            'tax_enabled' => true, 'tax_type' => 'ppn', 'tax_rate_bps' => 1100,
            'rounding_enabled' => true, 'rounding_unit' => 100, 'rounding_mode' => 'up',
            'payment_methods' => ['cash' => true, 'qris' => false, 'transfer' => true, 'edc' => false],
        ],
    ]);
    \App\Models\DiscountVoucher::query()->create([
        'id' => (string) Str::uuid(), 'store_id' => $this->store->id, 'code' => 'SAVE500', 'name' => 'Potongan Uji',
        'discount_type' => 'amount', 'discount_value' => 500, 'min_subtotal' => 0, 'active' => true,
        'starts_at' => now()->subMinute()->getTimestampMs(), 'ends_at' => now()->addMinute()->getTimestampMs(),
    ]);
    $this->actingAs($this->owner)->post(route('pos.checkout'), [
        'cashier_session_id' => $sessionId,
        'items' => [['product_id' => $product->id, 'qty' => 1]],
        'payment_allocations' => [['method' => 'cash', 'amount' => 10000]],
        'discount' => 0, 'discount_mode' => 'percentage', 'discount_value' => 10,
        'voucher_code' => 'save500', 'tax' => 999999,
        'idempotency_key' => (string) Str::uuid(),
    ])->assertRedirect()->assertSessionHas('pos_receipt');
    $sale = Sale::query()->where('session_id', $sessionId)->firstOrFail();
    expect($sale->subtotal)->toBe(10000)
        ->and($sale->discount)->toBe(1500)
        ->and($sale->voucher_discount)->toBe(500)
        ->and($sale->tax)->toBe(935)
        ->and($sale->rounding_amount)->toBe(65)
        ->and($sale->total)->toBe(9500);
});

it('rejects cross-store product/session checkout and insufficient stock without partial writes', function (): void {
    $sessionId = openWebPosSession($this->owner, 50000, 'Owner Kasir');
    $otherStore = makeStore('Outlet Lain');
    $otherOwner = makeMember($otherStore, 'owner');
    $foreignProduct = webProduct($otherStore, $otherOwner, ['name' => 'Rahasia', 'price' => 9000, 'track_stock' => 0]);
    $payload = [
        'cashier_session_id' => $sessionId,
        'items' => [['product_id' => $foreignProduct->id, 'qty' => 1]],
        'payment_allocations' => [['method' => 'cash', 'amount' => 9000]],
        'discount' => 0, 'tax' => 0, 'idempotency_key' => (string) Str::uuid(),
    ];
    $this->actingAs($this->owner)->post(route('pos.checkout'), $payload)->assertSessionHasErrors('items.0.product_id');
    $this->assertDatabaseCount('sales', 0);

    $product = webProduct($this->store, $this->owner, ['name' => 'Stok Terbatas', 'price' => 10000, 'track_stock' => 1, 'stock' => 1]);
    $payload['items'] = [['product_id' => $product->id, 'qty' => 2]];
    $payload['payment_allocations'] = [['method' => 'cash', 'amount' => 20000]];
    $this->actingAs($this->owner)->post(route('pos.checkout'), $payload)->assertSessionHasErrors('items');
    $this->assertDatabaseCount('sales', 0);
    $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 1]);

    $foreignSession = (string) Str::uuid();
    DB::table('cashier_sessions')->insert([
        'id' => $foreignSession, 'store_id' => $otherStore->id, 'created_by_user_id' => $otherOwner->id,
        'opened_by' => $otherOwner->name, 'opening_cash' => 50000, 'expected_cash' => 50000,
        'status' => 'open', 'origin_device' => 'web:'.$otherOwner->id,
        'opened_at' => ms(), 'created_at' => ms(), 'updated_at' => ms(),
    ]);
    $payload['cashier_session_id'] = $foreignSession;
    $payload['items'] = [['product_id' => $product->id, 'qty' => 1]];
    $payload['payment_allocations'] = [['method' => 'cash', 'amount' => 10000]];
    $this->actingAs($this->owner)->post(route('pos.checkout'), $payload)->assertSessionHasErrors('cashier_session_id');
    $this->assertDatabaseCount('sales', 0);
});

it('promotes manual items only after paid checkout and makes sale, cashflow, stock and retry atomic', function (): void {
    $sessionId = openWebPosSession($this->cashier, 12000, 'Name from spoofed value');
    $this->assertDatabaseHas('cashier_sessions', ['id' => $sessionId, 'opened_by' => $this->cashier->name]);
    $payload = [
        'cashier_session_id' => $sessionId, 'customer_name' => 'Pelanggan Roti',
        'items' => [['manual_item' => ['name' => 'Nasi Goreng Putih', 'price' => 25000], 'qty' => 1]],
        'payment_allocations' => [['method' => 'cash', 'amount' => 25000]],
        'discount' => 0, 'tax' => 0, 'idempotency_key' => (string) Str::uuid(),
    ];
    $invalidManualPayload = $payload;
    $invalidManualPayload['items'][0]['manual_item']['price'] = 0;
    $invalidManualPayload['idempotency_key'] = (string) Str::uuid();
    $this->actingAs($this->cashier)->post(route('pos.checkout'), $invalidManualPayload)
        ->assertSessionHasErrors('items.0.manual_item.price');

    $firstCheckout = $this->actingAs($this->cashier)->post(route('pos.checkout'), $payload)->assertRedirect()
        ->assertSessionHas('pos_receipt');
    $receipt = $firstCheckout->getSession()->get('pos_receipt');
    expect($receipt)->toMatchArray([
        'number' => Sale::query()->whereKey($saleId = DB::table('sales')->value('id'))->value('number'),
        'customer_name' => 'Pelanggan Roti', 'cashier_name' => $this->cashier->name,
        'total' => 25000, 'payment_method' => 'cash',
        'payment_allocations' => [['method' => 'cash', 'amount' => 25000]],
    ])->and($receipt['items'][0])->toMatchArray([
        'name_snapshot' => 'Nasi Goreng Putih', 'qty' => 1, 'line_total' => 25000, 'origin' => 'manual',
    ]);
    $this->assertDatabaseHas('web_pos_idempotency', [
        'idempotency_key' => $payload['idempotency_key'], 'sale_id' => $saleId,
        'receipt_snapshot' => json_encode($receipt, JSON_THROW_ON_ERROR),
    ]);
    $sale = Sale::query()->where('session_id', $sessionId)->firstOrFail();
    $item = DB::table('sale_items')->where('sale_id', $sale->id)->first();
    expect($item->origin)->toBe('manual')->and($item->name_snapshot)->toBe('Nasi Goreng Putih');
    $this->assertDatabaseHas('products', [
        'id' => $item->product_id, 'store_id' => $this->store->id,
        'name' => 'Nasi Goreng Putih', 'price' => 25000, 'track_stock' => 0,
    ]);
    $this->assertDatabaseHas('cashflow_entries', [
        'store_id' => $this->store->id, 'session_id' => $sessionId, 'source' => 'sale',
        'source_ref' => $sale->id, 'direction' => 'debit', 'amount' => 25000,
    ]);
    $this->actingAs($this->cashier)->post(route('pos.checkout'), $payload)->assertRedirect();
    expect(session('pos_receipt'))->toBe($receipt);
    $this->assertDatabaseCount('sales', 1);
    $payload['customer_name'] = 'Changed payload';
    $this->actingAs($this->cashier)->post(route('pos.checkout'), $payload)->assertStatus(409);
    $this->assertDatabaseCount('products', 1);

    Sanctum::actingAs($this->cashier);
    $this->getJson('/api/v1/sync/pull?entity=sales&since=0')->assertOk()
        ->assertJsonFragment(['id' => $sale->id, 'customer_name' => 'Pelanggan Roti']);
    $this->getJson('/api/v1/sync/pull?entity=sale_items&since=0')->assertOk()
        ->assertJsonFragment(['id' => $item->id, 'origin' => 'manual', 'name_snapshot' => 'Nasi Goreng Putih']);
    $this->getJson('/api/v1/sync/pull?entity=cashflow_entries&since=0')->assertOk()
        ->assertJsonFragment(['source_ref' => $sale->id, 'source' => 'sale', 'amount' => 25000]);
});
