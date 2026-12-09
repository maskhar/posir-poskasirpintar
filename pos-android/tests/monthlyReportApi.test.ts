import assert from 'node:assert/strict'
import test from 'node:test'
import { ApiClient, type MonthlyReportResponse } from '../src/services/api/client.ts'

const response: MonthlyReportResponse = {
  period: { from: '2026-12-01', to: '2026-12-31', timezone: 'Asia/Jakarta' },
  summary: {
    gross: 120000, refunds_confirmed: 10000, refunds_pending: 0, net: 110000,
    completed_orders: 4, void_count: 1, void_total: 5000,
  },
  daily: [{ date: '2026-12-01', gross: 120000, refunds_confirmed: 10000, net: 110000, completed_orders: 4, void_count: 1, void_total: 5000 }],
  payment_mix: [{ method: 'qris', count: 2, total: 70000 }],
  cashflow: { income: 120000, expense: 20000, net: 100000, daily: [{ date: '2026-12-01', income: 120000, expense: 20000, net: 100000 }] },
  generated_at: '2027-01-01T00:00:00+07:00',
}

test('monthly report request uses current bearer, device, and outlet scope', async () => {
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
    return new Response(JSON.stringify(response), { status: 200 })
  }) as typeof fetch

  try {
    const result = await api.monthlyReport('2026-12-01', '2026-12-31')
    assert.equal(requests[0]?.url, 'https://back-node.carubra.com/api/v1/reports/summary?from=2026-12-01&to=2026-12-31')
    assert.equal(requests[0]?.headers.get('Authorization'), 'Bearer owner-token')
    assert.equal(requests[0]?.headers.get('X-Device-Id'), 'device-1')
    assert.equal(requests[0]?.headers.get('X-Store-Id'), '17')
    assert.equal(result.summary.net, 110000)
    assert.equal(result.summary.void_count, 1)
    assert.equal(result.cashflow.daily?.[0]?.expense, 20000)
  } finally {
    globalThis.fetch = originalFetch
  }
})
