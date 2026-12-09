<?php

use Illuminate\Support\Str;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;
use App\Support\ReportPeriod;

beforeEach(function (): void {
    $this->store = makeStore('Outlet Laporan Bulanan');
    $this->owner = makeMember($this->store, 'owner');
});

it('defaults report period to the current calendar month in outlet timezone', function (): void {
    $timezone = config('app.timezone_display', 'Asia/Jakarta');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-02-18 15:00:00', $timezone));

    try {
        $period = ReportPeriod::make(null, null, null);

        expect($period->preset)->toBe('month')
            ->and($period->from->format('Y-m-d'))->toBe('2026-02-01')
            ->and($period->to->format('Y-m-d'))->toBe('2026-02-18');
    } finally {
        CarbonImmutable::setTestNow();
    }
});

function reportEpoch(string $localDate): int
{
    return CarbonImmutable::parse($localDate, config('app.timezone_display'))->getTimestampMs();
}

function reportSale(int $storeId, int $actorId, string $date, int $total, string $method = 'cash', ?array $allocations = null, int $status = 0): string
{
    $id = (string) Str::uuid();
    DB::table('sales')->insert([
        'id' => $id,
        'store_id' => $storeId,
        'session_id' => null,
        'number' => 'MR-'.Str::upper(Str::random(8)),
        'subtotal' => $total,
        'discount' => 0,
        'tax' => 0,
        'total' => $total,
        'paid' => $total,
        'change_due' => 0,
        'payment_method' => $method,
        'payment_allocations' => $allocations === null ? null : json_encode($allocations, JSON_THROW_ON_ERROR),
        'status' => $status === 1 ? 'void' : 'completed',
        'sold_at' => reportEpoch($date),
        'created_by_user_id' => $actorId,
        'origin_device' => 'monthly-report-test',
        'created_at' => reportEpoch($date),
        'updated_at' => reportEpoch($date),
        'deleted_at' => null,
        'sync_version' => 0,
    ]);

    return $id;
}

function reportCashflow(int $storeId, int $actorId, string $date, string $direction, int $amount): string
{
    $id = (string) Str::uuid();
    DB::table('cashflow_entries')->insert([
        'id' => $id,
        'store_id' => $storeId,
        'category_id' => null,
        'session_id' => null,
        'direction' => $direction,
        'amount' => $amount,
        'source' => 'manual',
        'source_ref' => null,
        'note' => 'Monthly report test',
        'occurred_at' => reportEpoch($date),
        'created_by_user_id' => $actorId,
        'origin_device' => 'monthly-report-test',
        'created_at' => reportEpoch($date),
        'updated_at' => reportEpoch($date),
        'deleted_at' => null,
        'sync_version' => 0,
    ]);

    return $id;
}

it('returns gross, confirmed refunds, net, void audit, tender mix, and cashflow for one outlet period', function (): void {
    $completed = reportSale($this->store->id, $this->owner->id, '2026-01-10 12:00:00', 20000, 'mixed', [
        ['method' => 'cash', 'amount' => 7000],
        ['method' => 'qris', 'amount' => 13000],
    ]);
    reportSale($this->store->id, $this->owner->id, '2026-01-20 12:00:00', 10000, 'transfer');
    reportSale($this->store->id, $this->owner->id, '2025-12-31 23:59:59', 90000);
    reportSale($this->store->id, $this->owner->id, '2026-02-01 00:00:00', 80000);
    $voided = reportSale($this->store->id, $this->owner->id, '2026-01-15 12:00:00', 7000, 'cash', null, 1);
    DB::table('sale_voids')->insert([
        'id' => (string) Str::uuid(),
        'store_id' => $this->store->id,
        'sale_id' => $voided,
        'reason' => 'Pesanan salah',
        'actor_user_id' => $this->owner->id,
        'actor_name_snapshot' => 'Owner',
        'approved_by_user_id' => $this->owner->id,
        'approver_name_snapshot' => 'Owner',
        'approval_method' => 'owner_password',
        'cash_returned_amount' => 0,
        'voided_at' => '2026-01-15 12:00:00',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $refundCashflowId = reportCashflow($this->store->id, $this->owner->id, '2026-01-20 13:00:00', 'credit', 3000);
    DB::table('sale_refunds')->insert([
        'id' => (string) Str::uuid(),
        'store_id' => $this->store->id,
        'sale_id' => $completed,
        'cashflow_entry_id' => $refundCashflowId,
        'amount' => 3000,
        'method' => 'cash',
        'reason' => 'Refund lama final',
        'idempotency_key' => (string) Str::uuid(),
        'actor_user_id' => $this->owner->id,
        'actor_name_snapshot' => 'Owner',
        'actor_email_snapshot' => $this->owner->email,
        'approved_by_user_id' => $this->owner->id,
        'approver_name_snapshot' => 'Owner',
        'approver_email_snapshot' => $this->owner->email,
        'stock_restored' => false,
        'refunded_at' => '2026-01-20 13:00:00',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    reportCashflow($this->store->id, $this->owner->id, '2026-01-05 13:00:00', 'debit', 4000);
    reportCashflow($this->store->id, $this->owner->id, '2026-01-06 13:00:00', 'credit', 1000);

    Sanctum::actingAs($this->owner);
    $this->getJson('/api/v1/reports/summary?from=2026-01-01&to=2026-01-31')
        ->assertOk()
        ->assertJsonPath('period.from', '2026-01-01')
        ->assertJsonPath('period.to', '2026-01-31')
        ->assertJsonPath('summary.gross', 30000)
        ->assertJsonPath('summary.refunds_confirmed', 3000)
        ->assertJsonPath('summary.refunds_pending', 0)
        ->assertJsonPath('summary.net', 27000)
        ->assertJsonPath('summary.completed_orders', 2)
        ->assertJsonPath('summary.void_count', 1)
        ->assertJsonPath('summary.void_total', 7000)
        ->assertJsonPath('daily.19.gross', 10000)
        ->assertJsonPath('daily.19.refunds_confirmed', 3000)
        ->assertJsonPath('daily.19.net', 7000)
        ->assertJsonFragment(['method' => 'cash', 'count' => 1, 'total' => 7000])
        ->assertJsonPath('cashflow.income', 4000)
        ->assertJsonPath('cashflow.expense', 4000)
        ->assertJsonPath('cashflow.net', 0)
        ->assertJsonPath('cashflow.daily.19.date', '2026-01-20')
        ->assertJsonPath('cashflow.daily.19.expense', 3000);
});

it('does not leak another outlet data and requires report permission', function (): void {
    $otherStore = makeStore('Outlet Lain');
    $otherOwner = makeMember($otherStore, 'owner');
    reportSale($otherStore->id, $otherOwner->id, '2026-01-10 12:00:00', 99000);

    Sanctum::actingAs($this->owner);
    $this->getJson('/api/v1/reports/summary?from=2026-01-01&to=2026-01-31')
        ->assertOk()
        ->assertJsonPath('summary.gross', 0)
        ->assertJsonPath('summary.completed_orders', 0);

    $cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($cashier);
    $this->getJson('/api/v1/reports/summary?from=2026-01-01&to=2026-01-31')->assertForbidden();
});

it('rejects malformed and overly long report periods', function (): void {
    Sanctum::actingAs($this->owner);
    $this->getJson('/api/v1/reports/summary?from=2026-01-31&to=2026-01-01')->assertUnprocessable();
    $this->getJson('/api/v1/reports/summary?from=2025-01-01&to=2026-12-31')->assertUnprocessable();
});
