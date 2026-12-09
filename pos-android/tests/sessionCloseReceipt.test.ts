import assert from 'node:assert/strict'
import test from 'node:test'
import { buildSessionCloseReceipt } from '../src/lib/receipt.ts'

const summary = {
  openingCash: 50_000,
  cashSales: 80_000,
  salesCount: 3,
  salesTotal: 150_000,
  refundTotal: 20_000,
  cashRefunds: 5_000,
  legacyRefundCount: 1,
  voidCount: 1,
  voidTotal: 30_000,
  cashReturnedTotal: 10_000,
  cashVoidReturns: 10_000,
  netSales: 130_000,
  manualIn: 10_000,
  manualOut: 2_000,
  expectedCash: 133_000,
  paymentBreakdown: [
    { method: 'cash', orders: 2, total: 80_000 },
    { method: 'qris', orders: 1, total: 70_000 },
  ],
  productBreakdown: [
    { name: 'Nasi Goreng', modifiersSnapshot: '[{"option_name":"Pedas"}]', quantity: 2, total: 60_000 },
  ],
}

test('session close receipt prints session/payment/cash/product reconciliation', () => {
  const receipt = buildSessionCloseReceipt({
    sessionId: 'session-123456789', openedAt: 1_765_000_000_000, closedAt: 1_765_003_600_000,
    cashierName: 'Ayu', summary, countedCash: 132_000, difference: -1_000,
    refundsComplete: true, storeName: 'Carubra Cafe',
  })
  const text = receipt.lines.map((line) => line.text).join('\n')
  assert.equal(receipt.title, 'Laporan tutup kasir session-')
  assert.match(text, /LAPORAN TUTUP KASIR/)
  assert.match(text, /Kasir sesi: Ayu/)
  assert.match(text, /Tunai \(2\)/)
  assert.match(text, /QRIS \(1\)/)
  assert.match(text, /Omzet selesai/)
  assert.match(text, /Void \(1\)/)
  assert.match(text, /Refund lama \(1\)/)
  assert.match(text, /Kas kembali Void/)
  assert.match(text, /Penjualan bersih/)
  assert.match(text, /Kas diharapkan/)
  assert.match(text, /Kas dihitung/)
  assert.match(text, /Selisih/)
  assert.match(text, /2 x Nasi Goreng/)
  assert.match(text, /Variasi: Pedas/)
  assert.doesNotMatch(text, /LAPORAN SEMENTARA/)
})

test('session close receipt marks unverified report and local pending sync', () => {
  const receipt = buildSessionCloseReceipt({
    sessionId: 'local-session', openedAt: 1_765_000_000_000, closedAt: 1_765_003_600_000,
    summary, countedCash: 133_000, difference: 0, refundsComplete: false, cashReconciliationComplete: false,
    pendingSync: true, storeName: 'Demo',
  })
  const text = receipt.lines.map((line) => line.text).join('\n')
  assert.doesNotMatch(text, /Refund lama.*Belum diverifikasi/)
  assert.match(text, /Penjualan bersih.*Belum final/)
  assert.match(text, /LAPORAN SEMENTARA: verifikasi server belum selesai/)
  assert.match(text, /rekonsiliasi kas masih sementara/)
  assert.match(text, /SALINAN LOKAL - BELUM TERSINKRON/)
})

test('verified session without historical refunds does not claim pending refund data', () => {
  const receipt = buildSessionCloseReceipt({
    sessionId: 'clean-session', openedAt: 1_765_000_000_000, closedAt: 1_765_003_600_000,
    summary: { ...summary, legacyRefundCount: 0, refundTotal: 0, cashRefunds: 0, netSales: summary.salesTotal },
    countedCash: 133_000, difference: 0, refundsComplete: true, storeName: 'Demo',
  })
  const text = receipt.lines.map((line) => line.text).join('\n')
  assert.doesNotMatch(text, /Refund lama|Riwayat refund lama|Belum diverifikasi/)
});
