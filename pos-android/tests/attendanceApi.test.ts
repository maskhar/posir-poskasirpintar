import assert from 'node:assert/strict'
import test from 'node:test'
import { ApiClient } from '@/services/api/client'

const record = {
  id: 'attendance-1', store_id: '17', user_id: '22', work_date: '2026-12-16',
  check_in_at: 1_797_437_000_000, check_out_at: null,
  check_in_latitude: -6.2, check_in_longitude: 106.8, check_in_accuracy_m: 12,
  check_in_distance_m: 35, check_in_verification_status: 'verified',
  check_out_latitude: null, check_out_longitude: null, check_out_accuracy_m: null,
  check_out_distance_m: null, check_out_verification_status: null,
}

function createApi() {
  return new ApiClient({
    baseUrl: () => 'https://api.example/api/v1', token: () => 'employee-token',
    deviceId: () => 'device-1', storeId: () => '17', onUnauthorized: () => assert.fail('unexpected 401'),
  })
}

test('attendance current reads status from active store', async () => {
  const originalFetch = globalThis.fetch
  const requests: { url: string; headers: Headers }[] = []
  globalThis.fetch = (async (url, init) => {
    requests.push({ url: String(url), headers: new Headers(init?.headers) })
    return new Response(JSON.stringify({ attendance: record }), { status: 200 })
  }) as typeof fetch

  try {
    assert.deepEqual(await createApi().attendanceCurrent(), { attendance: record })
    assert.equal(requests[0]?.url, 'https://api.example/api/v1/attendance/current')
    assert.equal(requests[0]?.headers.get('Authorization'), 'Bearer employee-token')
    assert.equal(requests[0]?.headers.get('X-Device-Id'), 'device-1')
    assert.equal(requests[0]?.headers.get('X-Store-Id'), '17')
  } finally { globalThis.fetch = originalFetch }
})

test('attendance check-in sends multipart selfie, location and idempotency key', async () => {
  const originalFetch = globalThis.fetch
  const requests: { url: string; init?: RequestInit }[] = []
  globalThis.fetch = (async (url, init) => {
    requests.push({ url: String(url), init })
    return new Response(JSON.stringify({ attendance: record }), { status: 201 })
  }) as typeof fetch

  try {
    const selfie = new Blob(['jpeg-bytes'], { type: 'image/jpeg' })
    const result = await createApi().attendanceCheckIn({
      idempotency_key: 'request-1', latitude: -6.2, longitude: 106.8,
      accuracy_m: 12, device_recorded_at: 1_797_437_000_000, selfie,
    })
    assert.deepEqual(result, { attendance: record })
    const request = requests[0]!
    const headers = new Headers(request.init?.headers)
    const body = request.init?.body as FormData
    assert.equal(request.url, 'https://api.example/api/v1/attendance/check-in')
    assert.equal(request.init?.method, 'POST')
    assert.equal(headers.get('Authorization'), 'Bearer employee-token')
    assert.equal(headers.get('X-Device-Id'), 'device-1')
    assert.equal(headers.get('X-Store-Id'), '17')
    assert.equal(headers.has('Content-Type'), false)
    assert.equal(body.get('idempotency_key'), 'request-1')
    assert.equal(body.get('latitude'), '-6.2')
    assert.equal(body.get('longitude'), '106.8')
    assert.equal(body.get('accuracy_m'), '12')
    assert.equal(body.get('device_recorded_at'), '1797437000000')
    assert.equal((body.get('selfie') as File).name, 'attendance-check-in.jpg')
  } finally { globalThis.fetch = originalFetch }
})

test('attendance check-out uses corresponding endpoint and selfie filename', async () => {
  const originalFetch = globalThis.fetch
  let url = ''
  let body: FormData | null = null
  globalThis.fetch = (async (input, init) => {
    url = String(input)
    body = init?.body as FormData
    return new Response(JSON.stringify({ attendance: { ...record, check_out_at: 1_797_472_000_000 } }), { status: 200 })
  }) as typeof fetch
  try {
    await createApi().attendanceCheckOut({
      idempotency_key: 'request-2', latitude: -6.2, longitude: 106.8,
      accuracy_m: 15, device_recorded_at: 1_797_472_000_000, selfie: new Blob(['jpeg'], { type: 'image/jpeg' }),
    })
    assert.equal(url, 'https://api.example/api/v1/attendance/check-out')
    assert.equal((body?.get('selfie') as File).name, 'attendance-check-out.jpg')
    assert.equal(body?.get('idempotency_key'), 'request-2')
  } finally { globalThis.fetch = originalFetch }
})
