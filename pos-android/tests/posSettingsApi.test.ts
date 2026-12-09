import assert from 'node:assert/strict'
import test from 'node:test'
import { ApiClient, type PosStoreSettings } from '@/services/api/client'

const settings: PosStoreSettings = {
  store_id: '17',
  receipt_settings: {
    show_store_address: true, show_store_phone: true, show_cashier_name: true,
    show_customer_name: false, show_payment_method: true, show_discount: true,
    show_tax: false, show_store_name: true, compact: false, one_line: true,
    header_text: 'Selamat datang', footer_text: 'Terima kasih',
  },
  qris_payload: '000201010212', qris_image_url: 'https://storage.example/qris.png',
  receipt_logo_url: 'https://storage.example/receipt-logo.png',
}

test('POS store settings read/write roundtrip carries outlet scope and shared receipt configuration', async () => {
  const requests: { url: string; method: string; body?: string; headers: Headers }[] = []
  const originalFetch = globalThis.fetch
  const api = new ApiClient({ baseUrl: () => 'https://api.example/api/v1', token: () => 'owner-token', deviceId: () => 'device-1', storeId: () => '17', onUnauthorized: () => assert.fail('unexpected 401') })
  globalThis.fetch = (async (url, init) => {
    requests.push({ url: String(url), method: String(init?.method), body: init?.body ? String(init.body) : undefined, headers: new Headers(init?.headers) })
    return new Response(JSON.stringify(settings), { status: 200 })
  }) as typeof fetch
  try {
    const loaded = await api.posSettings()
    const saved = await api.updatePosSettings({ receipt_settings: loaded.receipt_settings, qris_payload: loaded.qris_payload })
    assert.equal(saved.receipt_settings.one_line, true)
    assert.equal(requests[0]?.url, 'https://api.example/api/v1/pos/settings')
    assert.equal(requests[0]?.headers.get('X-Store-Id'), '17')
    assert.equal(requests[0]?.headers.get('Authorization'), 'Bearer owner-token')
    assert.deepEqual(JSON.parse(requests[1]?.body ?? '{}'), { receipt_settings: settings.receipt_settings, qris_payload: settings.qris_payload })
  } finally { globalThis.fetch = originalFetch }
})

test('QRIS and receipt logo uploads use current outlet-scoped multipart fields', async () => {
  const requests: { url: string; headers: Headers; body: FormData }[] = []
  const originalFetch = globalThis.fetch
  const api = new ApiClient({ baseUrl: () => 'https://api.example/api/v1', token: () => 'owner-token', deviceId: () => 'device-1', storeId: () => '17', onUnauthorized: () => assert.fail('unexpected 401') })
  globalThis.fetch = (async (url, init) => {
    requests.push({ url: String(url), headers: new Headers(init?.headers), body: init?.body as FormData })
    return new Response(JSON.stringify(settings), { status: 200 })
  }) as typeof fetch
  try {
    await api.uploadStoreQris({ payload: settings.qris_payload, image: new Blob(['qris']), filename: 'qris.png' })
    await api.uploadStoreReceiptLogo({ image: new Blob(['logo']), filename: 'receipt-logo.png' })
    assert.equal(requests[0]?.body.get('qris_payload'), settings.qris_payload)
    assert.equal(requests[0]?.body.get('qris_image') instanceof Blob, true)
    assert.equal(requests[1]?.body.get('receipt_logo') instanceof Blob, true)
    assert.equal(requests[0]?.headers.get('X-Store-Id'), '17')
    assert.equal(requests[1]?.url, 'https://api.example/api/v1/pos/settings')
  } finally { globalThis.fetch = originalFetch }
})

test('POS settings JSON and multipart requests pin explicitly selected outlet during a switch', async () => {
  const headers: Headers[] = []
  const originalFetch = globalThis.fetch
  let activeStore = '17'
  const api = new ApiClient({
    baseUrl: () => 'https://api.example/api/v1',
    token: () => 'owner-token', deviceId: () => 'device-1',
    storeId: () => activeStore,
    onUnauthorized: () => assert.fail('unexpected 401'),
  })
  globalThis.fetch = (async (_url, init) => {
    headers.push(new Headers(init?.headers))
    return new Response(JSON.stringify(settings), { status: 200 })
  }) as typeof fetch

  try {
    activeStore = '22'
    await api.posSettings('17')
    await api.updatePosSettings({ qris_payload: settings.qris_payload }, '17')
    await api.uploadStoreQris({ payload: settings.qris_payload }, '17')
    await api.uploadStoreReceiptLogo({ removeImage: true }, '17')
    assert.equal(headers.length, 4)
    for (const header of headers) assert.equal(header.get('X-Store-Id'), '17')
    assert.equal(activeStore, '22')
  } finally { globalThis.fetch = originalFetch }
})
