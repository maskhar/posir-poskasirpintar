import assert from 'node:assert/strict'
import test from 'node:test'
import { ApiClient, ApiError } from '../src/services/api/client.ts'

function makeClient(onUnauthorized: () => void) {
  return new ApiClient({
    baseUrl: () => 'https://api.example.test/api/v1',
    token: () => 'stale-token',
    deviceId: () => 'device-123',
    storeId: () => 'store-456',
    onUnauthorized,
  })
}

function jsonResponse(body: unknown, status: number): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

test('public email login, Google login, and registration omit stale auth and tenant headers', async () => {
  const originalFetch = globalThis.fetch
  const seen: Array<{ url: string; headers: Record<string, string> }> = []
  globalThis.fetch = (async (input: RequestInfo | URL, init?: RequestInit) => {
    seen.push({ url: String(input), headers: init?.headers as Record<string, string> })
    return jsonResponse({ token: 'new-token', user: { id: 'u1' }, stores: [] }, 200)
  }) as typeof fetch

  try {
    const client = makeClient(() => assert.fail('public endpoint must not clear old session on 401'))
    await client.loginEmail('user@example.test', 'password')
    await client.loginGoogle('google-id-token')
    await client.registerEmail('Owner', 'new@example.test', 'password')

    assert.equal(seen.length, 3)
    for (const request of seen) {
      assert.equal(request.headers.Authorization, undefined)
      assert.equal(request.headers['X-Store-Id'], undefined)
      assert.equal(request.headers['X-Device-Id'], 'device-123')
    }
    assert.deepEqual(seen.map((request) => new URL(request.url).pathname), [
      '/api/v1/auth/login', '/api/v1/auth/google', '/api/v1/auth/register',
    ])
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('public auth 401 preserves server message and does not clear prior local session', async () => {
  const originalFetch = globalThis.fetch
  let cleared = 0
  globalThis.fetch = (async () => jsonResponse({ message: 'Email atau kata sandi tidak cocok.' }, 401)) as typeof fetch

  try {
    const client = makeClient(() => { cleared += 1 })
    await assert.rejects(client.loginEmail('user@example.test', 'wrong'), (error: unknown) => {
      assert.ok(error instanceof ApiError)
      assert.equal(error.status, 401)
      assert.equal(error.message, 'Email atau kata sandi tidak cocok.')
      return true
    })
    assert.equal(cleared, 0)
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('authenticated endpoint 401 still triggers session invalidation', async () => {
  const originalFetch = globalThis.fetch
  let cleared = 0
  globalThis.fetch = (async () => jsonResponse({ message: 'Unauthenticated.' }, 401)) as typeof fetch

  try {
    const client = makeClient(() => { cleared += 1 })
    await assert.rejects(client.me(), (error: unknown) => {
      assert.ok(error instanceof ApiError)
      assert.equal(error.status, 401)
      assert.equal(error.message, 'Sesi berakhir, silakan masuk kembali.')
      return true
    })
    assert.equal(cleared, 1)
  } finally {
    globalThis.fetch = originalFetch
  }
})
