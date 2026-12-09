import type { CashierSession, Sale } from '@/db/types'
import type { CashierSessionReport } from '@/services/api/client'
import { summarizeSessionTenders } from '@/services/paymentAllocations'

type SettledSale = Pick<Sale, 'id' | 'status' | 'total' | 'paid' | 'change_due' | 'payment_method' | 'payment_allocations'>

/** Open sessions are verified previews; only closed reports must be final. */
export function validateSessionReport(report: CashierSessionReport, session: CashierSession, localSales: SettledSale[]): void {
  if (!report || report.session?.id !== session.id || report.session.status !== session.status) {
    throw new Error('Laporan server tidak cocok dengan sesi kasir aktif.')
  }
  if (!Array.isArray(report.transactions) || !Array.isArray(report.refunds) || !Array.isArray(report.voids)
    || !Array.isArray(report.post_close_void_corrections) || !report.summary || typeof report.is_final !== 'boolean') {
    throw new Error('Struktur laporan sesi server tidak lengkap.')
  }
  if (session.status === 'closed' && !report.is_final) throw new Error('Laporan sesi tertutup belum final menurut server.')
  const safeInt = (value: unknown) => Number.isSafeInteger(Number(value)) && Number(value) >= 0
  for (const field of ['orders_count', 'revenue', 'expected_cash'] as const) {
    if (!safeInt(report.summary[field])) throw new Error('Angka ringkasan sesi server tidak valid.')
  }
  if (!report.summary.payment_methods || typeof report.summary.payment_methods !== 'object' || Array.isArray(report.summary.payment_methods)
    || Object.entries(report.summary.payment_methods).some(([method, value]) => !['cash', 'qris', 'transfer', 'edc', 'mixed', 'split', 'other'].includes(method)
      || !safeInt(value))) {
    throw new Error('Ringkasan metode pembayaran server tidak valid.')
  }
  const localIds = new Set(localSales.map((sale) => sale.id))
  const reportIds = new Set<string>()
  for (const transaction of report.transactions) {
    if (typeof transaction.id !== 'string' || !transaction.id || reportIds.has(transaction.id) || !safeInt(transaction.total)) {
      throw new Error('Daftar transaksi laporan tidak cocok dengan sesi lokal.')
    }
    reportIds.add(transaction.id)
  }
  const settledIds = report.transactions.filter((transaction) => transaction.status !== 'open').map((transaction) => transaction.id)
  if (settledIds.length !== localIds.size || settledIds.some((id) => !localIds.has(id))) {
    throw new Error('Transaksi lokal dan server belum sama; sinkronkan sesi lalu muat ulang laporan.')
  }
  const localById = new Map(localSales.map((sale) => [sale.id, sale]))
  if (report.transactions.some((transaction) => transaction.status !== 'open'
    && (localById.get(transaction.id)?.status !== transaction.status || localById.get(transaction.id)?.total !== transaction.total))) {
    throw new Error('Status atau nominal transaksi lokal tidak cocok dengan server.')
  }
  const voidBySale = new Map(report.voids.map((item) => [item.sale_id, item]))
  if (voidBySale.size !== report.voids.length) throw new Error('Audit Void server memuat duplikasi transaksi.')
  const transactionById = new Map(report.transactions.map((item) => [item.id, item]))
  for (const entry of report.voids) {
    const transaction = transactionById.get(entry.sale_id)
    const audit = transaction?.void_audit
    if (!transaction || transaction.status !== 'void' || !audit || audit.reason !== entry.reason
      || audit.cash_returned_amount !== entry.cash_returned_amount
      || !safeInt(entry.amount) || !safeInt(entry.cash_returned_amount)) {
      throw new Error('Audit Void server tidak cocok dengan transaksi sesi.')
    }
  }
  if (report.transactions.some((transaction) => transaction.status === 'void' && !voidBySale.has(transaction.id))) {
    throw new Error('Audit Void server belum lengkap.')
  }
  const localTenders = summarizeSessionTenders(localSales.filter((sale) => sale.status === 'completed'), [])
  if (!localTenders.allocationUnknown) {
    const localPaymentMethods = localTenders
      .paymentBreakdown.reduce<Record<string, number>>((totals, row) => ({ ...totals, [row.method]: row.total }), {})
    const serverPaymentMethods = Object.fromEntries(Object.entries(report.summary.payment_methods).filter(([, amount]) => amount !== 0))
    if (JSON.stringify(Object.entries(localPaymentMethods).sort()) !== JSON.stringify(Object.entries(serverPaymentMethods).sort())) {
      throw new Error('Alokasi metode pembayaran lokal dan server berbeda.')
    }
  }
  if (report.void_count !== report.voids.length
    || report.void_total !== report.voids.reduce((total, item) => total + item.amount, 0)
    || report.cash_returned_total !== report.voids.reduce((total, item) => total + item.cash_returned_amount, 0)) {
    throw new Error('Total Void atau kas kembali tidak cocok dengan audit transaksi.')
  }
  for (const refund of report.refunds) {
    if (!refund.id || !localIds.has(refund.sale_id) || !safeInt(refund.amount) || refund.amount < 1
      || !['cash', 'qris', 'transfer', 'edc'].includes(refund.method)) {
      throw new Error('Rincian refund historis server tidak valid.')
    }
  }
}
