import assert from 'node:assert/strict'
import test from 'node:test'
import {
  CHECKOUT_LEASE_MS,
  PAYMENT_EVIDENCE_MAX_BYTES,
  computeReceiptSaleAmounts,
  computeCheckoutAmounts,
  hasCashierSession,
  isLeaseFresh,
  shouldBlockOfflineStock,
  validateEvidenceMetadata,
} from '../src/services/checkoutRules.ts'

test('diskon lalu voucher, pajak, lalu pembulatan mengikuti pengaturan outlet', () => {
  const result = computeCheckoutAmounts([{ price: 10_000, qty: 1 }], {
    mode: 'percentage', value: 10,
    voucher: { code: 'HEMAT', discount_type: 'amount', discount_value: 500, min_subtotal: 10_000, max_discount: null },
  }, { tax_enabled: true, tax_type: 'ppn', tax_rate_bps: 1100, rounding_enabled: true, rounding_unit: 100, rounding_mode: 'up' })
  assert.equal(result.discount, 1_500)
  assert.equal(result.tax, 935)
  assert.equal(result.totalBeforeRounding, 9_435)
  assert.equal(result.roundingAmount, 65)
  assert.equal(result.total, 9_500)
})

test('voucher tidak dipakai bila subtotal minimum tidak tercapai; pajak nonaktif tetap nol', () => {
  const result = computeCheckoutAmounts([{ price: 5_000, qty: 1 }], {
    mode: 'amount', value: 0,
    voucher: { code: 'MIN', discount_type: 'amount', discount_value: 1_000, min_subtotal: 10_000, max_discount: null },
  }, { tax_enabled: false, tax_type: 'pb1', tax_rate_bps: 1000, rounding_enabled: false, rounding_unit: 10, rounding_mode: 'down' })
  assert.equal(result.voucherCode, null)
  assert.equal(result.tax, 0)
  assert.equal(result.total, 5_000)
})

test('voucher kedaluwarsa tidak dapat dipilih pada waktu checkout lokal', () => {
  const result = computeCheckoutAmounts([{ price: 20_000, qty: 1 }], {
    mode: 'amount', value: 0,
    voucher: { code: 'OFFLINE', discount_type: 'amount', discount_value: 2_000, min_subtotal: 0, max_discount: null, ends_at: 1, active: true },
  }, { tax_enabled: false, tax_type: 'ppn', tax_rate_bps: 1100, rounding_enabled: false, rounding_unit: 100, rounding_mode: 'down' })
  assert.equal(result.voucherCode, null)
  assert.equal(result.voucherDiscount, 0)
  assert.equal(result.total, 20_000)
})

test('persentase checkout besar tetap presisi tanpa overflow antara', () => {
  const result = computeCheckoutAmounts([{ price: 8_000_000_000_000_000, qty: 1 }], {
    mode: 'percentage', value: 10,
  }, { tax_enabled: true, tax_type: 'ppn', tax_rate_bps: 1100, rounding_enabled: false, rounding_unit: 100, rounding_mode: 'down' })
  assert.equal(result.discount, 800_000_000_000_000)
  assert.equal(result.tax, 792_000_000_000_000)
  assert.equal(result.total, 7_992_000_000_000_000)
})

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
