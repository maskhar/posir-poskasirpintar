import assert from 'node:assert/strict'
import test from 'node:test'
import { ApiClient, type OnboardingState } from '../src/services/api/client.ts'

const draft = {
  owner_name: 'Bimo',
  owner_phone: null,
  business_name: 'Kedai Carubra',
  business_type: 'cafe',
  store_name: 'Cabang Utama',
  store_address: 'Jakarta',
  store_phone: null,
}

function client() {
  return new ApiClient({
    baseUrl: () => 'https://app.carubra.com/api/v1',
    token: () => 'access-token',
    deviceId: () => 'device-1',
    storeId: () => null,
    onUnauthorized: () => assert.fail('unexpected 401'),
  })
}

test('onboarding API uses raw backend state for load and partial save', async () => {
  const calls: Array<{ url: string; method: string; body?: string }> = []
  const previousFetch = globalThis.fetch
  globalThis.fetch = (async (input, init) => {
    calls.push({ url: String(input), method: String(init?.method), body: init?.body as string | undefined })
    return new Response(JSON.stringify({ status: 'pending', draft }), { status: 200 })
  }) as typeof fetch
  try {
    const api = client()
    const state: OnboardingState = await api.onboarding()
    assert.equal(state.status, 'pending')
    assert.equal(calls[0]?.url, 'https://app.carubra.com/api/v1/onboarding')
    assert.equal(calls[0]?.method, 'GET')
    const partial = { owner_name: 'Bimo', owner_phone: '0812' }
    await api.saveOnboarding(partial)
    assert.equal(calls[1]?.method, 'PUT')
    assert.deepEqual(JSON.parse(calls[1]?.body ?? '{}'), partial)
  } finally {
    globalThis.fetch = previousFetch
  }
})

test('complete onboarding posts without a body and keeps token out of response contract', async () => {
  const calls: Array<{ method: string; body?: string }> = []
  const previousFetch = globalThis.fetch
  const completed = {
    user: { id: '1', name: 'Bimo', email: 'bimo@example.test', avatar_url: null, current_store_id: '5', onboarding_status: 'completed' },
    stores: [{ id: '5', name: 'Cabang Utama', role: 'owner' }],
    onboarding: { status: 'completed', draft },
  }
  globalThis.fetch = (async (_input, init) => {
    calls.push({ method: String(init?.method), body: init?.body as string | undefined })
    return new Response(JSON.stringify(completed), { status: 200 })
  }) as typeof fetch
  try {
    const response = await client().completeOnboarding()
    assert.equal(calls[0]?.method, 'POST')
    assert.equal(calls[0]?.body, undefined)
    assert.equal('token' in response, false)
    assert.equal(response.user.onboarding_status, 'completed')
    assert.equal(response.stores[0]?.role, 'owner')
  } finally {
    globalThis.fetch = previousFetch
  }
})
