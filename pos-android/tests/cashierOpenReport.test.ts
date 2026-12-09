import assert from 'node:assert/strict'
import test from 'node:test'
import { validateSessionReport } from '../src/lib/cashierSessionReport.ts'
import type { CashierSession } from '../src/db/types.ts'
import type { CashierSessionReport } from '../src/services/api/client.ts'

function session(status: 'open' | 'closed'): CashierSession {
  return { id: 'session-1', status } as CashierSession
}

function report(status: 'open' | 'closed', isFinal: boolean): CashierSessionReport {
  return {
    session: { id: 'session-1', status, opened_at: '2026-12-05T09:00:00Z', closed_at: status === 'closed' ? '2026-12-05T10:00:00Z' : null },
    summary: { orders_count: 0, revenue: 0, expected_cash: 0, counted_cash: null, difference: null, payment_methods: {} },
    transactions: [], refunds: [], voids: [], void_count: 0, void_total: 0,
    cash_returned_total: 0, post_close_void_corrections: [], is_final: isFinal,
  }
}

test('open cashier session accepts verified draft report with is_final=false', () => {
  assert.doesNotThrow(() => validateSessionReport(report('open', false), session('open'), []))
})

test('closed cashier session requires final report from server', () => {
  assert.throws(() => validateSessionReport(report('closed', false), session('closed'), []), /belum final/)
  assert.doesNotThrow(() => validateSessionReport(report('closed', true), session('closed'), []))
})

test('accepts backend zero-valued other payment bucket but rejects unrecognized methods', () => {
  const value = report('closed', true)
  value.summary.payment_methods = { cash: 0, qris: 0, transfer: 0, edc: 0, mixed: 0, other: 0 }
  assert.doesNotThrow(() => validateSessionReport(value, session('closed'), []))
  value.summary.payment_methods = { ...value.summary.payment_methods, unsupported: 1 }
  assert.throws(() => validateSessionReport(value, session('closed'), []), /metode pembayaran server tidak valid/i)
})

test('verified session checks server net tender allocation against mixed local checkout', () => {
  const local = {
    id: 'sale-mixed', status: 'completed', total: 15_000, paid: 20_000, change_due: 5_000,
    payment_method: 'mixed', payment_allocations: JSON.stringify([
      { method: 'cash', amount: 13_000 }, { method: 'qris', amount: 7_000 },
    ]),
  }
  const value = report('open', false)
  value.transactions = [{ id: local.id, status: 'completed', total: local.total }]
  value.summary.orders_count = 1
  value.summary.revenue = local.total
  value.summary.payment_methods = { cash: 8000, qris: 7000 }
  assert.doesNotThrow(() => validateSessionReport(value, session('open'), [local]))
  value.summary.payment_methods.cash = 7000
  assert.throws(() => validateSessionReport(value, session('open'), [local]), /metode pembayaran lokal dan server berbeda/i)
})

test('closed session report rejects stale local sale status even when sale IDs match', () => {
  const local = {
    id: 'sale-1', status: 'completed', total: 15_000, paid: 15_000, change_due: 0,
    payment_method: 'cash', payment_allocations: null,
  }
  const value = report('closed', true)
  value.transactions = [{ id: local.id, status: 'void', total: local.total }]
  value.summary.orders_count = 0
  value.summary.revenue = 0
  assert.throws(() => validateSessionReport(value, session('closed'), [local]), /status atau nominal transaksi lokal tidak cocok/i)
})
