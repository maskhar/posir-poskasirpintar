<?php

use App\Actions\Sale\IssueRefund;
use App\Models\Sale;
use App\Support\StoreContext;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;

it('retires the legacy refund action without writing refund or cashflow rows', function (): void {
    $store = makeStore('Outlet refund lama');
    $owner = makeMember($store, 'owner');
    StoreContext::set($store);
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($store->id);
    Auth::login($owner);

    $saleId = (string) \Illuminate\Support\Str::uuid();
    \Illuminate\Support\Facades\DB::table('sales')->insert([
        'id' => $saleId, 'store_id' => $store->id, 'number' => 'REFUND-RETIRED-001',
        'subtotal' => 30000, 'discount' => 0, 'tax' => 0, 'total' => 30000,
        'paid' => 30000, 'change_due' => 0, 'payment_method' => 'cash',
        'status' => 'completed', 'created_at' => ms(), 'updated_at' => ms(),
    ]);
    $sale = Sale::withoutGlobalScopes()->findOrFail($saleId);

    expect(fn () => app(IssueRefund::class)->handle(
        $sale, $owner, 12000, 'cash', 'Permintaan legacy', (string) \Illuminate\Support\Str::uuid(),
    ))->toThrow(GoneHttpException::class);

    $this->assertDatabaseCount('sale_refunds', 0);
    $this->assertDatabaseCount('cashflow_entries', 0);
    $this->assertDatabaseHas('sales', ['id' => $saleId, 'status' => 'completed']);
});
