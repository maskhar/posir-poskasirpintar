import assert from 'node:assert/strict'
import test from 'node:test'
import { writeFile } from 'node:fs/promises'
import { renderMonthlyReportPdf, renderSalesPdf } from '../src/lib/pdfReport.ts'
import type { MonthlyReportResponse } from '../src/services/api/client.ts'

const range = { from: 1_700_000_000_000, to: 1_700_086_400_000 }

test('PDF report uses a styled summary, payment table, grouped transaction rows, and honest sync notes', async () => {
  const bytes = renderSalesPdf({
    filename: 'synthetic.pdf',
    range,
    storeName: 'Demo Cafe',
    sales: [
      { id: 'sale-1', number: 'D-001', status: 'completed', payment_method: 'cash', total: 10000, subtotal: 10000, discount: 0, tax: 0, paid: 10000, change_due: 0, sold_at: range.from, dirty: 1 } as never,
      { id: 'sale-2', number: 'D-002', status: 'completed', payment_method: 'qris', total: 20000, subtotal: 20000, discount: 0, tax: 0, paid: 20000, change_due: 0, sold_at: range.from + 1, dirty: 0 } as never,
      { id: 'sale-3', number: 'D-003', status: 'void', payment_method: 'split', total: 3000, subtotal: 3000, discount: 0, tax: 0, paid: 3000, change_due: 0, sold_at: range.from + 2, dirty: 0 } as never,
    ],
    items: [
      { id: 'item-1', sale_id: 'sale-1', name_snapshot: 'X'.repeat(150), qty: 1, price_snapshot: 10000, line_total: 10000 },
      { id: 'item-2', sale_id: 'sale-2', name_snapshot: 'Nasi Goreng', qty: 2, price_snapshot: 10000, line_total: 20000 },
    ] as never,
  })
  const content = new TextDecoder().decode(bytes)
  assert.match(content, /^%PDF-1\.4/)
  assert.match(content, /POSIR - POS KASIR PINTAR/)
  assert.match(content, /Laporan transaksi/)
  assert.match(content, /TRANSAKSI SELESAI/)
  assert.match(content, /PENJUALAN BRUTO/)
  assert.match(content, /RINGKASAN METODE PEMBAYARAN/)
  assert.match(content, /Tunai/)
  assert.match(content, /QRIS/)
  assert.match(content, /IDR 30,000/)
  assert.match(content, /OFFLINE/)
  assert.match(content, /VOID \/ DIBATALKAN/)
  assert.match(content, /Server tidak diperiksa ulang saat PDF dibuat/)
  assert.match(content, /Refund dari perangkat lain mungkin belum tercantum/)
  assert.match(content, /Metode dibagi sesuai alokasi yang tersedia/)
  assert.match(content, /Halaman 1 dari 1/)
  assert.ok((content.match(/\(X+\) Tj/g)?.length ?? 0) >= 2)
  assert.match(content, /startxref\n\d+\n%%EOF$/)
  if (process.env.CARUBRA_PDF_FIXTURE) await writeFile(process.env.CARUBRA_PDF_FIXTURE, bytes)
})

test('PDF refund section keeps device-local scope and mixed-tender caveat visible', () => {
  const bytes = renderSalesPdf({
    filename: 'refund.pdf',
    range,
    storeName: 'Demo Cafe', sales: [], items: [],
    refunds: [{ id: 'refund-1', sale_id: 'sale-1', amount: 5000, method: 'transfer', refunded_at: '2023-11-14T23:00:00.000Z', reason: 'Keliru', stock_restored: false }],
  })
  const content = new TextDecoder().decode(bytes)
  assert.match(content, /Refund termuat: 1 transaksi, IDR 5,000/)
  assert.match(content, /RINCIAN REFUND/)
  assert.match(content, /ID transaksi/)
  assert.match(content, /Transfer/)
  assert.match(content, /Refund dari perangkat lain mungkin belum tercantum/)
  assert.match(content, /Metode dibagi sesuai alokasi yang tersedia/)
  assert.match(content, /Tidak ada transaksi pada rentang ini/)
})

test('PDF breaks mixed payment into net tender amounts without double counting cash change', () => {
  const sale = {
    id: 'mixed-1', number: 'DEMO-100', status: 'completed', payment_method: 'mixed',
    payment_allocations: JSON.stringify([{ method: 'cash', amount: 13000 }, { method: 'qris', amount: 7000 }]),
    total: 15000, subtotal: 15000, discount: 0, tax: 0, paid: 20000, change_due: 5000,
    sold_at: range.from, dirty: 0,
  } as never
  const content = new TextDecoder().decode(renderSalesPdf({ filename: 'mixed.pdf', range, storeName: 'Demo', sales: [sale], items: [] }))
  assert.match(content, /Tunai diterima IDR 13,000/)
  assert.match(content, /QRIS IDR 7,000/)
  assert.doesNotMatch(content, /Alokasi tender tidak tersedia/)
  assert.match(content, /Total penjualan selesai/)
})

test('long report paginates based on layout and repeats clear page numbering', async () => {
  const sales = Array.from({ length: 90 }, (_, index) => ({
    id: `sale-${index}`, number: `DEMO-${index}`, status: 'completed',
    payment_method: index % 2 ? 'qris' : 'cash', total: 10000, subtotal: 10000,
    discount: 0, tax: 0, paid: 10000, change_due: 0,
    sold_at: range.from + index, dirty: index === 0 ? 1 : 0,
  })) as never
  const pdf = renderSalesPdf({ filename: 'demo.pdf', range, storeName: 'Demo Cafe', sales, items: [] })
  const content = new TextDecoder().decode(pdf)
  assert.match(content, /90 transactions|90 transaksi/)
  assert.match(content, /IDR 900,000/)
  assert.match(content, /Halaman 1 dari (?:[2-9]|\d{2,})/)
  assert.match(content, /Halaman \d+ dari \d+/)
  if (process.env.CARUBRA_PDF_MULTI_FIXTURE) await writeFile(process.env.CARUBRA_PDF_MULTI_FIXTURE, pdf)
})

test('monthly PDF separates net sales, Void, cashflow, and unsynced local transactions', () => {
  const report: MonthlyReportResponse = {
    period: { from: '2026-12-01', to: '2026-12-31', timezone: 'Asia/Jakarta' },
    summary: { gross: 100000, refunds_confirmed: 5000, refunds_pending: 0, net: 95000, completed_orders: 8, void_count: 1, void_total: 12000 },
    daily: [{ date: '2026-12-01', gross: 100000, refunds_confirmed: 5000, net: 95000, completed_orders: 8, void_count: 1, void_total: 12000 }],
    payment_mix: [{ method: 'qris', count: 3, total: 40000 }],
    cashflow: { income: 100000, expense: 20000, net: 80000, daily: [{ date: '2026-12-01', income: 100000, expense: 20000, net: 80000 }] },
    generated_at: '2027-01-01T00:00:00+07:00',
  }
  const content = new TextDecoder().decode(renderMonthlyReportPdf({
    storeName: 'Demo Cafe', report, localPending: { count: 2, gross: 30000 },
  }))

  assert.match(content, /Ringkasan laporan bulanan/)
  assert.match(content, /PENJUALAN BERSIH/)
  assert.match(content, /REFUND TERCATAT/)
  assert.match(content, /VOID/)
  assert.match(content, /ARUS KAS BERSIH/)
  assert.match(content, /METODE PEMBAYARAN/)
  assert.match(content, /RINCIAN HARIAN/)
  assert.match(content, /zona waktu Asia\/Jakarta/)
  assert.match(content, /2 transaksi lokal/)
  assert.match(content, /belum masuk angka server/)
})

test('monthly PDF labels device-only report provisional and not server verified', () => {
  const report: MonthlyReportResponse = {
    period: { from: '2026-12-01', to: '2026-12-31', timezone: 'Asia/Jakarta' },
    summary: { gross: 12000, refunds_confirmed: 2000, refunds_pending: 0, net: 10000, completed_orders: 1, void_count: 0, void_total: 0 },
    daily: [{ date: '2026-12-01', gross: 12000, refunds_confirmed: 2000, net: 10000, completed_orders: 1, void_count: 0, void_total: 0 }],
    payment_mix: [],
    cashflow: { income: 12000, expense: 0, net: 12000, daily: [{ date: '2026-12-01', income: 12000, expense: 0, net: 12000 }] },
    generated_at: '2026-12-31T12:00:00+07:00',
  }
  const content = new TextDecoder().decode(renderMonthlyReportPdf({
    storeName: 'Demo Cafe', report, localPending: { count: 1, gross: 12000 }, source: 'device',
  }))
  assert.match(content, /Laporan sementara dihitung dari data perangkat/)
  assert.match(content, /belum diverifikasi server/)
  assert.match(content, /PENJUALAN BERSIH/)
  assert.match(content, /RINCIAN HARIAN/)
})
