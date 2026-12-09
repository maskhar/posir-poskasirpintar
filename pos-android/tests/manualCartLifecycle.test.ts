import test from 'node:test'
import assert from 'node:assert/strict'
import { createPinia, setActivePinia } from 'pinia'
import { useCartStore } from '@/stores/cart'
import { manualItemDraft, validManualItemPrice } from '@/lib/manualItemFlow'
import { materializeManualLines } from '@/services/manualCartItems'
import type { Db } from '@/db/types'

test('manual POS flow validates price before description and normalizes the description', () => {
  assert.equal(validManualItemPrice(0), false)
  assert.equal(manualItemDraft(0, 'Nasi Goreng Putih'), null)
  assert.equal(manualItemDraft(18000, '   '), null)
  assert.deepEqual(manualItemDraft(18000, ' Nasi Goreng Putih '), { price: 18000, name: 'Nasi Goreng Putih' })
})

test('manual item remains cart-only across open-bill hold/resume and disappears when discarded', () => {
  setActivePinia(createPinia())
  const cart = useCartStore()
  assert.equal(cart.addManual(' Nasi Goreng Putih ', 18000), true)
  cart.markOpenBillCustomer('Rina')
  const held = { bill: { id: 'bill-1', label: 'Rina' }, snapshot: cart.snapshot() }
  assert.equal(held.snapshot.lines[0]?.isManual, true)
  assert.equal(held.snapshot.lines[0]?.name, 'Nasi Goreng Putih')
  assert.equal(held.snapshot.customerName, 'Rina')

  cart.clear()
  cart.loadOpenBill(held)
  assert.equal(cart.lines.length, 1)
  assert.equal(cart.lines[0]?.isManual, true)
  // Discard only clears temporary cart state; no product repository is called.
  cart.clear()
  assert.equal(cart.isEmpty, true)
  assert.equal(cart.activeOpenBillId, null)
})

test('discarded manual cart item creates no catalog row; paid checkout materializes it', async () => {
  setActivePinia(createPinia())
  const cart = useCartStore()
  const writes: string[] = []
  const db: Db = {
    inTransaction: true,
    query: async <T>() => [] as T[],
    run: async (sql) => { writes.push(sql); return { changes: 1 } },
    execute: async () => {},
    transaction: async <T>(fn: (tx: Db) => Promise<T>) => fn(db),
  }
  const draft = manualItemDraft(18000, ' Nasi Goreng Putih ')
  assert.ok(draft)
  cart.addManual(draft.name, draft.price)
  assert.equal(writes.length, 0)
  cart.clear()
  await materializeManualLines(db, cart.lines.map((line) => ({
    productId: null, isManual: true, name: line.name, price: line.price, qty: line.qty,
  })))
  assert.equal(writes.length, 0)

  cart.addManual(draft.name, draft.price)
  const paidLines = await materializeManualLines(db, cart.lines.map((line) => ({
    productId: null, isManual: true, name: line.name, price: line.price, qty: line.qty,
  })))
  assert.equal(paidLines[0]?.name, 'Nasi Goreng Putih')
  assert.equal(writes.filter((sql) => sql.includes('INSERT INTO products')).length, 1)
})
