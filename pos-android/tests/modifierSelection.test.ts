import assert from 'node:assert/strict'
import test from 'node:test'
import { computeReceiptSaleAmounts } from '../src/services/checkoutRules.ts'
import { createPinia, setActivePinia } from 'pinia'
import { useCartStore } from '../src/stores/cart.ts'
import { availableModifierQuantity, productModifierChoices, selectedModifierSnapshots, assertValidModifiersForSale } from '../src/services/modifierSelection.ts'
import type { Product } from '../src/db/types.ts'

const assignments = [
  { id: 'assign-1', product_id: 'p1', modifier_group_id: 'g1', required: 1, min_select: 1, max_select: 1, sort_order: 0 },
  { id: 'assign-2', product_id: 'p1', modifier_group_id: 'g2', required: 0, min_select: 0, max_select: 2, sort_order: 1 },
]
const groups = [
  { id: 'g1', name: 'Level', sort_order: 0, active: 1 },
  { id: 'g2', name: 'Topping', sort_order: 1, active: 1 },
]
const options = [
  { id: 'o1', group_id: 'g1', name: 'Pedas', price_delta: 2000, sort_order: 0, active: 1 },
  { id: 'o2', group_id: 'g1', name: 'Manis', price_delta: 0, sort_order: 1, active: 1 },
  { id: 'o3', group_id: 'g2', name: 'Keju', price_delta: 3000, sort_order: 0, active: 1 },
]

function db() {
  return {
    async query(sql: string, params: unknown[] = []) {
      if (sql.includes('product_modifier_groups')) return assignments
      if (sql.includes('FROM modifier_groups')) return groups.filter((group) => group.id === params[0])
      if (sql.includes('FROM modifier_options')) {
        return options.filter((option) => option.group_id === params[0])
      }
      return []
    },
  }
}

test('required product variation cannot be skipped; optional variations stay optional', async () => {
  const choices = await productModifierChoices(db() as never, 'p1')
  assert.equal(choices.length, 2)
  assert.throws(() => selectedModifierSnapshots(choices, []), /Pilih 1-1 variasi Level/)
  assert.deepEqual(selectedModifierSnapshots(choices, ['o1']).map((choice) => choice.option_id), ['o1'])
})

test('modifier price is per unit, cart line and checkout totals multiply by quantity', async () => {
  const choices = await productModifierChoices(db() as never, 'p1')
  const selected = selectedModifierSnapshots(choices, ['o1', 'o3'])
  const modifierTotal = selected.reduce((sum, option) => sum + option.price_delta, 0)
  assert.equal(modifierTotal, 5000)
  assert.deepEqual(computeReceiptSaleAmounts([{ price: 20000, qty: 3, modifierTotal, modifiers: selected }]), {
    subtotal: 75000, discount: 0, total: 75000,
  })
  await assertValidModifiersForSale(db() as never, [{ productId: 'p1', modifiers: selected, modifierTotal }])
  await assert.rejects(assertValidModifiersForSale(db() as never, [{ productId: 'p1', modifiers: [], modifierTotal: 0 }]), /Pilih 1-1 variasi Level/)
})

test('variation quantity respects existing variants, stock, and protected offline reserve', () => {
  const product = { id: 'p1', track_stock: 1, stock: 5 }
  const lines = [{ productId: 'p1', qty: 2 }, { productId: 'other', qty: 1 }]
  assert.equal(availableModifierQuantity(product, lines), 3)
  assert.equal(availableModifierQuantity(product, lines, 2), 1)
  assert.equal(availableModifierQuantity(product, [{ productId: 'p1', qty: 3 }], 2), 0)
  assert.equal(availableModifierQuantity({ ...product, track_stock: 0 }, lines), 999)
})

test('choosing three variations in one dialog adds a single line with three units and correct total', async () => {
  setActivePinia(createPinia())
  const cart = useCartStore()
  const product = { id: 'p1', name: 'Nasi Goreng', price: 20000, track_stock: 1, stock: 4, image_path: null } as Product
  const choices = await productModifierChoices(db() as never, 'p1')
  const selected = selectedModifierSnapshots(choices, ['o1', 'o3'])
  assert.equal(availableModifierQuantity(product, cart.lines), 4)
  for (let quantity = 0; quantity < 3; quantity++) cart.add(product, selected)
  assert.equal(cart.lines.length, 1)
  assert.equal(cart.lines[0]?.qty, 3)
  assert.equal(cart.count, 3)
  assert.equal(cart.total, 75000)
  assert.equal(availableModifierQuantity(product, cart.lines), 1)
})
