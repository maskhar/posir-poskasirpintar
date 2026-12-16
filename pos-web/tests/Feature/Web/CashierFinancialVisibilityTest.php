<?php

beforeEach(function () {
    $this->store = makeStore('Toko Kasir');
    $this->owner = makeMember($this->store, 'owner');
    $this->cashier = makeMember($this->store, 'cashier');
});

it('does not send financial dashboard props to a cashier', function () {
    $this->actingAs($this->cashier)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('can_see_reports', false)
            ->missing('today')
            ->missing('trend')
            ->missing('open_session')
            ->missing('recent_sales')
        );
});

it('denies cashflow and revenue session pages to a cashier', function () {
    $this->actingAs($this->cashier)->get(route('cashflow.index'))->assertForbidden();
    $this->actingAs($this->cashier)->get(route('sessions.index'))->assertForbidden();
    $this->actingAs($this->cashier)->get(route('sales.index'))->assertForbidden();
    $this->actingAs($this->cashier)->get(route('store.edit'))->assertForbidden();
});

it('keeps the financial dashboard, cashflow and sessions available to the owner', function () {
    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('can_see_reports', true)
            ->has('today')
            ->has('trend')
            ->has('recent_sales')
        );

    $this->actingAs($this->owner)->get(route('cashflow.index'))->assertOk();
    $this->actingAs($this->owner)->get(route('sessions.index'))->assertOk();
});

it('includes the cashier session close time in the sessions history props', function () {
    $closedAt = ms();

    DB::table('cashier_sessions')->insert([
        'id' => 'session-with-close-time',
        'store_id' => $this->store->id,
        'created_by_user_id' => $this->cashier->id,
        'opened_by' => $this->cashier->name,
        'opened_at' => $closedAt - 3600000,
        'closed_at' => $closedAt,
        'opening_cash' => 50000,
        'expected_cash' => 50000,
        'counted_cash' => 50000,
        'difference' => 0,
        'status' => 'closed',
        'origin_device' => 'device-session-history',
        'created_at' => $closedAt - 3600000,
        'updated_at' => $closedAt,
    ]);

    $this->actingAs($this->owner)
        ->get(route('sessions.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Sessions/Index')
            ->where('sessions.data.0.closed_at', $closedAt)
        );
});
