import assert from 'node:assert/strict'
import test from 'node:test'
import { ApiClient } from '@/services/api/client'

const profile = {
  store_id: '17',
  name: 'Carubra Studio - Transaksi',
  owner_name: 'Mas Kharisman',
  logo_url: 'https://storage.example/stores/17/logo.png?v=1',
  logo_configured: true,
}

test('store profile GET is scoped to the requested outlet', async () => {
  const requests: { url: string; method: string; headers: Headers }[] = []
  const originalFetch = globalThis.fetch
  const api = new ApiClient({
    baseUrl: () => 'https://api.example/api/v1', token: () => 'owner-token',
    deviceId: () => 'device-1', storeId: () => '22', onUnauthorized: () => assert.fail('unexpected 401'),
  })
  globalThis.fetch = (async (url, init) => {
    requests.push({ url: String(url), method: String(init?.method), headers: new Headers(init?.headers) })
    return new Response(JSON.stringify(profile), { status: 200 })
  }) as typeof fetch

  try {
    const result = await api.storeProfile('17')
    assert.equal(result.name, profile.name)
    assert.equal(requests[0]?.url, 'https://api.example/api/v1/stores/17/profile')
    assert.equal(requests[0]?.method, 'GET')
    assert.equal(requests[0]?.headers.get('X-Store-Id'), '17')
    assert.equal(requests[0]?.headers.get('Authorization'), 'Bearer owner-token')
  } finally { globalThis.fetch = originalFetch }
})

test('store profile update sends multipart data with Laravel PUT method spoof and explicit outlet', async () => {
  const requests: { url: string; method: string; headers: Headers; body: FormData }[] = []
  const originalFetch = globalThis.fetch
  const api = new ApiClient({
    baseUrl: () => 'https://api.example/api/v1', token: () => 'owner-token',
    deviceId: () => 'device-1', storeId: () => '22', onUnauthorized: () => assert.fail('unexpected 401'),
  })
  globalThis.fetch = (async (url, init) => {
    requests.push({ url: String(url), method: String(init?.method), headers: new Headers(init?.headers), body: init?.body as FormData })
    return new Response(JSON.stringify(profile), { status: 200 })
  }) as typeof fetch

  try {
    await api.updateStoreProfile({
      name: profile.name, owner_name: profile.owner_name, logo: new Blob(['logo']), filename: 'store.png',
    }, '17')
    const request = requests[0]!
    assert.equal(request.url, 'https://api.example/api/v1/stores/17/profile')
    assert.equal(request.method, 'POST')
    assert.equal(request.headers.get('X-Store-Id'), '17')
    assert.equal(request.headers.get('Authorization'), 'Bearer owner-token')
    assert.equal(request.body.get('_method'), 'PUT')
    assert.equal(request.body.get('name'), profile.name)
    assert.equal(request.body.get('owner_name'), profile.owner_name)
    assert.equal(request.body.get('logo') instanceof Blob, true)
  } finally { globalThis.fetch = originalFetch }
})
