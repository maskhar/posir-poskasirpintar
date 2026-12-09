import assert from 'node:assert/strict'
import test from 'node:test'
import {
  CHECKOUT_LEASE_MS,
  PAYMENT_EVIDENCE_MAX_BYTES,
  computeReceiptSaleAmounts,
  hasCashierSession,
  isLeaseFresh,
  shouldBlockOfflineStock,
  validateEvidenceMetadata,
} from '../src/services/checkoutRules.ts'

test('pembayaran wajib punya sesi kasir aktif', () => {
  assert.equal(hasCashierSession(undefined), false)
  assert.equal(hasCashierSession(null), false)
  assert.equal(hasCashierSession(' '), false)
  assert.equal(hasCashierSession('session-1'), true)
})

test('nego mengubah total baris 10 × 8.000 menjadi 50.000 melalui diskon 30.000', () => {
  const price = 8_000
  const qty = 10
  const discount = price * qty - 50_000
  const amounts = computeReceiptSaleAmounts([{ price, qty, discount }])
  assert.equal(discount, 30_000)
  assert.deepEqual(amounts, { subtotal: 50_000, discount: 0, total: 50_000 })
  assert.equal(price * qty - discount, 50_000)
})

test('diskon manual baris dan diskon transaksi terpisah', () => {
  assert.deepEqual(computeReceiptSaleAmounts([{ price: 8_000, qty: 10, discount: 10_000 }], 5_000), {
    subtotal: 70_000, discount: 5_000, total: 65_000,
  })
  assert.throws(() => computeReceiptSaleAmounts([{ price: 8_000, qty: 1, discount: 9_000 }]), /Diskon item/)
})

test('stok offline <=2 tidak boleh dijual, tidak ada larangan bagi non-stock', () => {
  assert.equal(shouldBlockOfflineStock(true, 2), true)
  assert.equal(shouldBlockOfflineStock(true, 1), true)
  assert.equal(shouldBlockOfflineStock(true, 0), true)
  assert.equal(shouldBlockOfflineStock(true, 3), false)
  assert.equal(shouldBlockOfflineStock(false, 1), false)
})

test('lease monotonic tepat 60 menit, rollback, dan reboot gagal aman', () => {
  assert.equal(isLeaseFresh(9, 10_000, 9, 10_000 + CHECKOUT_LEASE_MS - 1), true)
  assert.equal(isLeaseFresh(9, 10_000, 9, 10_000 + CHECKOUT_LEASE_MS), false)
  assert.equal(isLeaseFresh(9, 10_000, 9, 9_999), false)
  assert.equal(isLeaseFresh(9, 10_000, 10, 10_001), false)
  assert.equal(isLeaseFresh(NaN, 0, 9, 1), false)
})

test('bukti pembayaran: tipe, batas ukuran, metode, dan total', () => {
  const valid = { mime: 'image/jpeg', size: 123, amount: 50_000, saleTotal: 50_000, paymentMethod: 'qris', saleMethod: 'qris' }
  assert.equal(validateEvidenceMetadata(valid), null)
  assert.equal(validateEvidenceMetadata({ ...valid, mime: 'image/svg+xml' }) !== null, true)
  assert.equal(validateEvidenceMetadata({ ...valid, size: PAYMENT_EVIDENCE_MAX_BYTES + 1 }) !== null, true)
  assert.equal(validateEvidenceMetadata({ ...valid, size: 0 }) !== null, true)
  assert.equal(validateEvidenceMetadata({ ...valid, amount: 49_999 }) !== null, true)
  assert.equal(validateEvidenceMetadata({ ...valid, paymentMethod: 'cash', saleMethod: 'cash' }) !== null, true)
  assert.equal(validateEvidenceMetadata({ ...valid, saleMethod: 'transfer' }) !== null, true)
  assert.equal(validateEvidenceMetadata({ ...valid, paymentMethod: 'edc', saleMethod: 'edc' }), null)
  assert.equal(validateEvidenceMetadata({ ...valid, paymentMethod: 'transfer', saleMethod: 'transfer' }), null)
})
