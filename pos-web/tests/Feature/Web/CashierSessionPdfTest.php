<?php

use Illuminate\Support\Str;
use Barryvdh\DomPDF\Facade\Pdf;

beforeEach(function () {
    $this->store = makeStore('Outlet PDF');
    $this->owner = makeMember($this->store, 'owner');
    $this->sessionId = 'session-pdf-'.Str::uuid();
});

function pdfSession(int $storeId, int $ownerId, string $id, string $status = 'closed'): void
{
    DB::table('cashier_sessions')->insert([
        'id' => $id,
        'store_id' => $storeId,
        'opened_at' => ms(100),
        'closed_at' => $status === 'closed' ? ms(500) : null,
        'opening_cash' => 100000,
        'expected_cash' => 120000,
        'counted_cash' => $status === 'closed' ? 119000 : null,
        'difference' => $status === 'closed' ? -1000 : null,
        'status' => $status,
        'opened_by' => 'Kasir PDF',
        'note' => null,
        'created_by_user_id' => $ownerId,
        'origin_device' => 'device-pdf',
        'created_at' => ms(100),
        'updated_at' => ms(500),
        'deleted_at' => null,
        'sync_version' => 0,
    ]);
}

it('downloads a finalized session as a real A4 PDF attachment', function () {
    pdfSession($this->store->id, $this->owner->id, $this->sessionId);

    $saleId = (string) Str::uuid();
    DB::table('sales')->insert([
        'id' => $saleId, 'store_id' => $this->store->id, 'session_id' => $this->sessionId,
        'number' => 'PDF-001', 'subtotal' => 15000, 'discount' => 0, 'tax' => 0,
        'total' => 15000, 'paid' => 15000, 'change_due' => 0, 'payment_method' => 'cash',
        'status' => 'void', 'customer_name' => 'Pelanggan PDF', 'created_by_user_id' => $this->owner->id,
        'origin_device' => 'device-pdf', 'created_at' => ms(200), 'updated_at' => ms(200),
        'deleted_at' => null, 'sync_version' => 0,
    ]);
    DB::table('sale_items')->insert([
        'id' => (string) Str::uuid(), 'store_id' => $this->store->id, 'sale_id' => $saleId,
        'product_id' => null, 'name_snapshot' => 'Nasi Goreng Putih', 'origin' => 'manual',
        'price_snapshot' => 15000, 'qty' => 1, 'discount' => 0, 'line_total' => 15000,
        'created_by_user_id' => $this->owner->id, 'origin_device' => 'device-pdf',
        'created_at' => ms(200), 'updated_at' => ms(200), 'deleted_at' => null, 'sync_version' => 0,
    ]);
    DB::table('sale_voids')->insert([
        'id' => (string) Str::uuid(), 'store_id' => $this->store->id, 'sale_id' => $saleId,
        'reason' => 'Salah input', 'actor_user_id' => $this->owner->id, 'actor_name_snapshot' => 'Kasir',
        'approved_by_user_id' => $this->owner->id, 'approver_name_snapshot' => 'Owner',
        'approval_method' => 'owner_password', 'cash_returned_amount' => 5000,
        'voided_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $response = $this->actingAs($this->owner)->get(route('sessions.pdf', $this->sessionId));

    $response->assertOk()
        ->assertHeader('content-type', 'application/pdf')
        ->assertHeader('content-disposition', 'attachment; filename=laporan-sesi-kasir-'.$this->sessionId.'.pdf');
    expect($response->getContent())->toStartWith('%PDF-');

    // Kas kembali setelah sesi ditutup: laporan final tidak boleh mengubah snapshot kas saat tutup.
    $this->get(route('sessions.show', $this->sessionId))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('summary.cash_returned_total', 0)
            ->where('post_close_void_corrections.0.cash_returned_amount', 5000));

    $pdf = Mockery::mock(\Barryvdh\DomPDF\PDF::class);
    $pdf->shouldReceive('setPaper')->once()->with('a4', 'portrait')->andReturnSelf();
    $pdf->shouldReceive('download')->once()->andReturn(response('PDF', 200, ['Content-Type' => 'application/pdf']));
    Pdf::shouldReceive('loadView')->once()->with('sessions.report-pdf', Mockery::on(function (array $data): bool {
        expect($data['summary']['cash_returned_total'])->toBe(0)
            ->and($data['post_close_corrections'][0]['cash_returned_amount'])->toBe(5000);

        return true;
    }))->andReturn($pdf);
    $this->get(route('sessions.pdf', $this->sessionId))->assertOk();
});

it('does not generate the final PDF for an open session', function () {
    pdfSession($this->store->id, $this->owner->id, $this->sessionId, 'open');

    $this->actingAs($this->owner)
        ->get(route('sessions.pdf', $this->sessionId))
        ->assertStatus(409);
});

it('does not expose another outlet session PDF', function () {
    $otherStore = makeStore('Outlet Privat');
    $otherOwner = makeMember($otherStore, 'owner');
    $otherSessionId = 'session-pdf-'.Str::uuid();
    pdfSession($otherStore->id, $otherOwner->id, $otherSessionId);

    $this->actingAs($this->owner)
        ->get(route('sessions.pdf', $otherSessionId))
        ->assertForbidden();
});

it('sends net split-tender breakdowns to the session PDF renderer', function () {
    pdfSession($this->store->id, $this->owner->id, $this->sessionId);
    $saleId = (string) Str::uuid();
    DB::table('sales')->insert([
        'id' => $saleId, 'store_id' => $this->store->id, 'session_id' => $this->sessionId,
        'number' => 'PDF-SPLIT-001', 'subtotal' => 18000, 'discount' => 0, 'tax' => 0,
        'total' => 18000, 'paid' => 20000, 'change_due' => 2000, 'payment_method' => 'mixed',
        'payment_allocations' => json_encode([
            ['method' => 'cash', 'amount' => 7000], ['method' => 'qris', 'amount' => 13000],
        ], JSON_THROW_ON_ERROR),
        'status' => 'completed', 'customer_name' => 'Pelanggan Split', 'created_by_user_id' => $this->owner->id,
        'origin_device' => 'device-pdf', 'sold_at' => ms(200), 'created_at' => ms(200), 'updated_at' => ms(200),
        'deleted_at' => null, 'sync_version' => 0,
    ]);

    $pdf = Mockery::mock(\Barryvdh\DomPDF\PDF::class);
    $pdf->shouldReceive('setPaper')->once()->with('a4', 'portrait')->andReturnSelf();
    $pdf->shouldReceive('download')->once()->andReturn(response('PDF', 200, ['Content-Type' => 'application/pdf']));
    Pdf::shouldReceive('loadView')->once()->with('sessions.report-pdf', Mockery::on(function (array $data): bool {
        expect($data['summary']['payment_methods']['cash'])->toBe(5000)
            ->and($data['summary']['payment_methods']['qris'])->toBe(13000)
            ->and($data['transactions'][0]['payment_allocations'])->toBe(['cash' => 5000, 'qris' => 13000]);

        return true;
    }))->andReturn($pdf);

    $this->actingAs($this->owner)->get(route('sessions.pdf', $this->sessionId))->assertOk();
});

it('renders a mixed-tender session as a real PDF without layout exceptions', function () {
    pdfSession($this->store->id, $this->owner->id, $this->sessionId);
    DB::table('sales')->insert([
        'id' => (string) Str::uuid(), 'store_id' => $this->store->id, 'session_id' => $this->sessionId,
        'number' => 'PDF-SPLIT-RENDER-001', 'subtotal' => 18000, 'discount' => 0, 'tax' => 0,
        'total' => 18000, 'paid' => 20000, 'change_due' => 2000, 'payment_method' => 'mixed',
        'payment_allocations' => json_encode([
            ['method' => 'cash', 'amount' => 7000], ['method' => 'qris', 'amount' => 13000],
        ], JSON_THROW_ON_ERROR),
        'status' => 'completed', 'customer_name' => 'Pelanggan Split', 'created_by_user_id' => $this->owner->id,
        'origin_device' => 'device-pdf', 'sold_at' => ms(200), 'created_at' => ms(200), 'updated_at' => ms(200),
        'deleted_at' => null, 'sync_version' => 0,
    ]);

    $response = $this->actingAs($this->owner)->get(route('sessions.pdf', $this->sessionId))->assertOk();
    expect($response->getContent())->toStartWith('%PDF-');
});
