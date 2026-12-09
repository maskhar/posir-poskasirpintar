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
