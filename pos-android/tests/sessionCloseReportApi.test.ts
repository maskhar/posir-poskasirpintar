import assert from 'node:assert/strict'
import test from 'node:test'
import { ApiClient } from '../src/services/api/client.ts'

test('session refund report uses authenticated token, device, and active store headers', async () => {
  const originalFetch = globalThis.fetch
  const requests: { url: string; headers: Headers }[] = []
  const api = new ApiClient({
    baseUrl: () => 'https://back-node.carubra.com/api/v1',
    token: () => 'owner-token',
    deviceId: () => 'device-1',
    storeId: () => '17',
    onUnauthorized: () => assert.fail('unexpected 401'),
  })
  globalThis.fetch = (async (url, init) => {
    requests.push({ url: String(url), headers: new Headers(init?.headers) })
    return new Response(JSON.stringify({
      session_id: 'shift-1',
      refunds: [{ id: 'refund-1', sale_id: 'sale-1', amount: 5000, method: 'cash', refunded_at: '2026-12-05T10:00:00Z' }],
      total_amount: 5000,
      cash_amount: 5000,
    }), { status: 200 })
  }) as typeof fetch

  try {
    const report = await api.sessionRefunds('shift/1')
    assert.equal(requests[0]?.url, 'https://back-node.carubra.com/api/v1/cashier-sessions/shift%2F1/refunds')
    assert.equal(requests[0]?.headers.get('Authorization'), 'Bearer owner-token')
    assert.equal(requests[0]?.headers.get('X-Device-Id'), 'device-1')
    assert.equal(requests[0]?.headers.get('X-Store-Id'), '17')
    assert.equal(report.refunds[0]?.amount, 5000)
    assert.equal(report.cash_amount, 5000)
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('session report retrieves Void audit with authenticated store context', async () => {
  const originalFetch = globalThis.fetch
  const requests: { url: string; headers: Headers }[] = []
  const api = new ApiClient({
    baseUrl: () => 'https://back-node.carubra.com/api/v1',
    token: () => 'owner-token', deviceId: () => 'device-1', storeId: () => '17',
    onUnauthorized: () => assert.fail('unexpected 401'),
  })
  globalThis.fetch = (async (url, init) => {
    requests.push({ url: String(url), headers: new Headers(init?.headers) })
    return new Response(JSON.stringify({ session: { id: 'shift/1', status: 'closed' }, void_count: 1, is_final: true }), { status: 200 })
  }) as typeof fetch
  try {
    const report = await api.cashierSessionReport('shift/1')
    assert.equal(requests[0]?.url, 'https://back-node.carubra.com/api/v1/cashier-sessions/shift%2F1/report')
    assert.equal(requests[0]?.headers.get('Authorization'), 'Bearer owner-token')
    assert.equal(requests[0]?.headers.get('X-Device-Id'), 'device-1')
    assert.equal(requests[0]?.headers.get('X-Store-Id'), '17')
    assert.equal(report.void_count, 1)
  } finally {
    globalThis.fetch = originalFetch
  }
})
