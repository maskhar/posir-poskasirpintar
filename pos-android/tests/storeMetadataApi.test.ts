import assert from 'node:assert/strict'
import test from 'node:test'
import { ApiClient } from '../src/services/api/client.ts'

test('owner store metadata update sends name, address, and phone to the owner-scoped API', async () => {
  const requests: Array<{ url: string; method: string; body?: string; headers: Headers }> = []
  const previousFetch = globalThis.fetch
  const api = new ApiClient({
    baseUrl: () => 'https://app.carubra.com/api/v1',
    token: () => 'owner-token',
    deviceId: () => 'device-1',
    storeId: () => 'current-store',
    onUnauthorized: () => assert.fail('unexpected 401'),
  })

  globalThis.fetch = (async (input, init) => {
    requests.push({
      url: String(input),
      method: String(init?.method),
      body: init?.body as string | undefined,
      headers: new Headers(init?.headers),
    })
    return new Response(JSON.stringify({
      store: { id: 'store/2', name: 'Cabang Baru', address: 'Jl. Melati 2', phone: '0812345678', role: 'owner' },
    }), { status: 200 })
  }) as typeof fetch

  try {
    const response = await api.updateStore('store/2', {
      name: 'Cabang Baru',
      address: 'Jl. Melati 2',
      phone: '0812345678',
    })

    assert.equal(requests[0]?.url, 'https://app.carubra.com/api/v1/stores/store%2F2')
    assert.equal(requests[0]?.method, 'PATCH')
    assert.equal(requests[0]?.headers.get('Authorization'), 'Bearer owner-token')
    assert.deepEqual(JSON.parse(requests[0]?.body ?? '{}'), {
      name: 'Cabang Baru',
      address: 'Jl. Melati 2',
      phone: '0812345678',
    })
    assert.deepEqual(response.store, {
      id: 'store/2',
      name: 'Cabang Baru',
      address: 'Jl. Melati 2',
      phone: '0812345678',
      role: 'owner',
    })
  } finally {
    globalThis.fetch = previousFetch
  }
})

