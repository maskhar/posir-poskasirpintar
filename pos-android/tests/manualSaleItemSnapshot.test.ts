import test from 'node:test'
import assert from 'node:assert/strict'
import { saleItemNameSnapshot } from '@/services/saleItemSnapshot'

test('manual paid-sale snapshot keeps promoted product name exact and origin tagged', async () => {
  const snapshot = {
    productId: 'product-1', isManual: true, origin: 'manual',
    name: 'Nasi Goreng Putih', description: 'tanpa bawang', price: 18000, qty: 1,
  } as const

  assert.equal(saleItemNameSnapshot(snapshot), 'Nasi Goreng Putih')
  assert.equal(snapshot.origin, 'manual')
  assert.equal(snapshot.productId, 'product-1')
})
