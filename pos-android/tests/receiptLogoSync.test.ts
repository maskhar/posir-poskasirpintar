import test from 'node:test'
import assert from 'node:assert/strict'
import { resolveCloudReceiptLogo } from '@/stores/settings'

test('receipt logo retries the same URL after a transient download failure', async () => {
  const url = 'https://storage.example.test/store/receipt-logo.png'
  const previousUrl = 'https://storage.example.test/store/old-logo.png'
  const previousData = 'data:image/png;base64,b2xk'
  let attempts = 0

  const fetcher = async (requestedUrl: string) => {
    assert.equal(requestedUrl, url)
    attempts++
    if (attempts === 1) throw new Error('temporary network failure')
    return { ok: true, blob: async () => new Blob(['logo']) }
  }
  const readDataUrl = async () => 'data:image/png;base64,bmV3'

  await assert.rejects(
    resolveCloudReceiptLogo(url, previousUrl, previousData, fetcher, readDataUrl),
    /temporary network failure/,
  )

  // Failed fetch/decode never commits the new URL; next cloud refresh retries it.
  const retried = await resolveCloudReceiptLogo(url, previousUrl, previousData, fetcher, readDataUrl)
  assert.deepEqual(retried, { url, data: 'data:image/png;base64,bmV3' })
  assert.equal(attempts, 2)
})

test('receipt logo with unchanged URL skips redundant download only when image data exists', async () => {
  const url = 'https://storage.example.test/store/receipt-logo.png'
  let attempts = 0
  const fetcher = async () => {
    attempts++
    return { ok: true, blob: async () => new Blob(['logo']) }
  }

  const cached = await resolveCloudReceiptLogo(url, url, 'data:image/png;base64,Y2FjaGVk', fetcher)
  assert.deepEqual(cached, { url, data: 'data:image/png;base64,Y2FjaGVk' })
  assert.equal(attempts, 0)

  const missingData = await resolveCloudReceiptLogo(url, url, null, fetcher, async () => 'data:new-logo')
  assert.deepEqual(missingData, { url, data: 'data:new-logo' })
  assert.equal(attempts, 1)
})

test('null receipt logo clears URL and cached image', async () => {
  const cleared = await resolveCloudReceiptLogo(null, 'https://storage.example.test/logo.png', 'data:image/png;base64,Y2FjaGVk')
  assert.deepEqual(cleared, { url: null, data: null })
})
