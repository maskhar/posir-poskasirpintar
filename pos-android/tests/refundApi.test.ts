import assert from 'node:assert/strict'
import test from 'node:test'
import { ApiClient } from '../src/services/api/client.ts'
import { clearPendingRefund, readPendingRefund, readVerifiedRefunds, recordVerifiedRefund, savePendingRefund } from '../src/services/refundReceipts.ts'

test('refund request uses active authenticated store and keeps idempotency payload', async () => {
  const requests: { url: string; body: Record<string, unknown>; headers: Headers }[] = []
  const originalFetch = globalThis.fetch
  const api = new ApiClient({
    baseUrl: () => 'https://back-node.carubra.com/api/v1', token: () => 'owner-token',
    deviceId: () => 'device-1', storeId: () => '17', onUnauthorized: () => assert.fail('unexpected 401'),
  })
  globalThis.fetch = (async (url, init) => {
    requests.push({ url: String(url), body: JSON.parse(String(init?.body)), headers: new Headers(init?.headers) })
    return new Response(JSON.stringify({
      refund: { id: 'refund-1', sale_id: 'sale-1', amount: 5000, method: 'cash', reason: 'Pesanan keliru', refunded_at: '2026-12-04T10:00:00Z', stock_restored: false },
      remaining_refundable: 5000, method_allocation_verified: false, warning: 'Alokasi belum tersedia.',
    }), { status: 201 })
  }) as typeof fetch
  try {
    const payload = { amount: 5000, method: 'cash' as const, reason: 'Pesanan keliru', idempotency_key: '3a165a47-5031-4262-ab4d-6fbbd421b058', session_id: 'cashier-session-17', password: 'owner-password' }
    const result = await api.refundSale('sale/1', payload)
    assert.equal(requests[0]?.url, 'https://back-node.carubra.com/api/v1/sales/sale%2F1/refunds')
    assert.equal(requests[0]?.headers.get('Authorization'), 'Bearer owner-token')
    assert.equal(requests[0]?.headers.get('X-Store-Id'), '17')
    assert.deepEqual(requests[0]?.body, payload)
    assert.equal(result.refund.amount, 5000)
    assert.equal(result.method_allocation_verified, false)
  } finally { globalThis.fetch = originalFetch }
})

test('refund retry draft and PDF cache accept only confirmed server refund rows', () => {
  const original = Object.getOwnPropertyDescriptor(globalThis, 'localStorage')
  const values = new Map<string, string>()
  Object.defineProperty(globalThis, 'localStorage', { configurable: true, value: {
    getItem: (key: string) => values.get(key) ?? null,
    setItem: (key: string, value: string) => { values.set(key, value) },
    removeItem: (key: string) => { values.delete(key) },
  } })
  try {
    const draft = { key: '3a165a47-5031-4262-ab4d-6fbbd421b058', amount: 5000, method: 'cash' as const, reason: 'Pesanan keliru', session_id: 'cashier-session-17' }
    savePendingRefund('17', 'sale-1', draft)
    assert.deepEqual(readPendingRefund('17', 'sale-1'), draft)
    // Retry reuses the exact cash session even after UI has loaded a different shift.
    assert.equal(readPendingRefund('17', 'sale-1')?.session_id, 'cashier-session-17')
    recordVerifiedRefund('17', { id: 'refund-1', sale_id: 'sale-1', amount: 5000, method: 'cash', reason: 'Pesanan keliru', refunded_at: '2026-12-04T10:00:00Z', stock_restored: false })
    assert.equal(readVerifiedRefunds('17').length, 1)
    assert.equal(readVerifiedRefunds('18').length, 0)
    clearPendingRefund('17', 'sale-1')
    assert.equal(readPendingRefund('17', 'sale-1'), null)
  } finally {
    if (original) Object.defineProperty(globalThis, 'localStorage', original)
    else Reflect.deleteProperty(globalThis, 'localStorage')
  }
})
