import assert from 'node:assert/strict'
import test from 'node:test'
import { assertPayment, CheckoutError } from '../src/services/checkout.contract.ts'
import { netCashForSale, parsePaymentAllocations, salesPayloadForApi, settledTenderAmounts, summarizeSessionTenders } from '../src/services/paymentAllocations.ts'

const sale = {
  payment_method: 'mixed', payment_allocations: JSON.stringify([
    { method: 'cash', amount: 13_000 }, { method: 'qris', amount: 7_000 },
  ]), total: 15_000, paid: 20_000, change_due: 5_000,
}

test('split payment cash is net of change; do not guess legacy split', () => {
  assert.deepEqual(settledTenderAmounts(sale), [
    { method: 'cash', amount: 8_000 }, { method: 'qris', amount: 7_000 },
  ])
  assert.equal(netCashForSale(sale), 8_000)
  assert.equal(netCashForSale({ ...sale, payment_allocations: null }), null)
  assert.deepEqual(settledTenderAmounts({ ...sale, payment_method: 'cash', payment_allocations: null }), [{ method: 'cash', amount: 15_000 }])
})

test('checkout rejects duplicate tender, underpayment, non-cash change, and tampered evidence', () => {
  const payment = { lines: [], paymentMethod: 'mixed', paid: 20_000, paymentAllocations: [
    { method: 'cash', amount: 13_000 }, { method: 'qris', amount: 7_000 },
  ] } as const
  assert.doesNotThrow(() => assertPayment(payment, 15_000))
  assert.throws(() => assertPayment({ ...payment, paid: 14_000 }, 15_000), CheckoutError)
  assert.throws(() => assertPayment({ ...payment, paymentAllocations: [
    { method: 'cash', amount: 1_000 }, { method: 'qris', amount: 19_000 },
  ] }, 15_000), /kembalian hanya dari tunai/i)
  assert.throws(() => assertPayment({ ...payment, paymentAllocations: [
    { method: 'qris', amount: 13_000 }, { method: 'qris', amount: 7_000 },
  ] }, 15_000), CheckoutError)
  assert.throws(() => assertPayment({ ...payment, evidence: {
    photo: new Blob(['ok'], { type: 'image/png' }), storeId: 's', deviceId: 'd',
    paymentMethod: 'qris', amount: 15_000,
  } }, 15_000), /satu tender non-tunai/i)
  assert.doesNotThrow(() => assertPayment({ ...payment, evidence: {
    photo: new Blob(['ok'], { type: 'image/png' }), storeId: 's', deviceId: 'd',
    paymentMethod: 'qris', amount: 7_000,
  } }, 15_000))
})

test('sync converts JSON TEXT to array and rejects malformed or unsupported tender', () => {
  const wire = salesPayloadForApi(sale) as Record<string, unknown>
  assert.deepEqual(wire.payment_allocations, parsePaymentAllocations(sale.payment_allocations))
  assert.equal((salesPayloadForApi({ ...sale, payment_allocations: null }) as Record<string, unknown>).payment_allocations, null)
  assert.throws(() => salesPayloadForApi({ ...sale, payment_allocations: '[{"method":"wallet","amount":7000}]' }), /Alokasi pembayaran lokal tidak valid/)
  assert.equal(parsePaymentAllocations('[{"method":"cash","amount":4000},{"method":"cash","amount":4000}]'), null)
  assert.equal(parsePaymentAllocations('[{"method":"cash","amount":0},{"method":"qris","amount":15000}]'), null)
  assert.throws(() => salesPayloadForApi({ ...sale, payment_allocations: JSON.stringify([
    { method: 'cash', amount: 12_000 }, { method: 'qris', amount: 7_000 },
  ]) }), /Nominal alokasi pembayaran tidak sesuai/)
  assert.throws(() => salesPayloadForApi({ ...sale, change_due: 6_000 }), /Nominal alokasi pembayaran tidak sesuai/)
  assert.equal(netCashForSale({ ...sale, payment_allocations: '[{"method":"qris","amount":20000}]' }), null)
})

test('cashier session splits tender totals and keeps void cash in physical drawer until returned', async () => {
  const summary = summarizeSessionTenders([sale], [sale])
  assert.equal(summary.cashSales, 16_000)
  assert.equal(summary.allocationUnknown, false)
  assert.deepEqual(summary.paymentBreakdown, [
    { method: 'cash', orders: 1, total: 8000 }, { method: 'qris', orders: 1, total: 7000 },
  ])
  const unknown = summarizeSessionTenders([{ ...sale, payment_allocations: null }], [])
  assert.equal(unknown.allocationUnknown, true)
  assert.equal(unknown.cashSales, 0)
  assert.deepEqual(unknown.paymentBreakdown, [{ method: 'Alokasi tidak tersedia', orders: 1, total: 15000 }])
})
