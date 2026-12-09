import type { Sale, SaleItem } from '@/db/types'
import type { ReceiptJob, ReceiptLine } from '@/services/capabilities/registry'
import { formatRupiah } from './money'
import { formatDateTime } from './datetime'
import type { SessionCashSummary } from '@/repositories/cashierSession.repo'
import { parsePaymentAllocations, settledTenderAmounts } from '@/services/paymentAllocations'

export interface ReceiptOpts {
  storeName: string
  storeOwner?: string
  storeAddress?: string | null
  storePhone?: string | null
  cashierName?: string | null
  width?: number // karakter per baris (monospace); default 32 ala thermal 58mm
  logo?: string | null // PNG/JPEG data URL; rasterized by thermal printer
  header?: string
  footer?: string
  compact?: boolean
  oneLine?: boolean
  showBrand?: boolean
  showStoreAddress?: boolean
  showStorePhone?: boolean
  showCashierName?: boolean
  showCustomerName?: boolean
  showPaymentMethod?: boolean
  showDiscount?: boolean
  showTax?: boolean
}

type ReceiptErrorDetail =
  | { readonly kind: 'open-sale'; readonly number: string }
  | { readonly kind: 'missing-sold-at'; readonly number: string }

export class ReceiptError extends Error {
  readonly name = 'ReceiptError'
  readonly detail: ReceiptErrorDetail

  constructor(detail: ReceiptErrorDetail) {
    super(receiptErrorMessage(detail))
    this.detail = detail
  }
}

const PAY_LABEL: Record<string, string> = {
  cash: 'Tunai',
  qris: 'QRIS',
  transfer: 'Transfer',
  edc: 'EDC',
  mixed: 'Campuran',
  split: 'Campuran',
}

export interface SessionCloseReceiptInput {
  sessionId: string
  openedAt: number
  closedAt: number
  cashierName?: string | null
  summary: SessionCashSummary
  countedCash: number
  difference: number
  refundsComplete: boolean
  cashReconciliationComplete?: boolean
  pendingSync?: boolean
  storeName: string
  width?: number
  logo?: string | null
  header?: string
  footer?: string
}

function receiptErrorMessage(detail: ReceiptErrorDetail): string {
  switch (detail.kind) {
    case 'open-sale':
      return `Open Bill ${detail.number} belum dapat dicetak`
    case 'missing-sold-at':
      return `Waktu pembayaran untuk transaksi ${detail.number} tidak tersedia`
  }
}

function completedSaleTime(sale: Sale): number {
  if (sale.status === 'open') {
    throw new ReceiptError({ kind: 'open-sale', number: sale.number })
  }
  const soldAt = sale.sold_at
  if (soldAt === null) {
    throw new ReceiptError({ kind: 'missing-sold-at', number: sale.number })
  }
  return soldAt
}

/** Amounts must use printable single-byte ASCII; Intl IDR may include NBSP. */
function receiptAmount(amount: number): string {
  return formatRupiah(amount).replace(/[\u00a0\u202f]/g, ' ')
}

/** Baris dua kolom rata kiri-kanan (monospace), keeping amount intact. */
function row(left: string, right: string, width: number): string {
  // Leave one column clear at the right edge; some printers clip the last cell.
  const safeWidth = Math.max(1, width - 1)
  if (right.length >= safeWidth) return right
  const l = left.slice(0, safeWidth - right.length - 1)
  const gap = Math.max(1, safeWidth - l.length - right.length)
  return l + ' '.repeat(gap) + right
}

/** Bangun ReceiptJob dari sale + items → dipakai printer capability apa pun. */
export function buildReceipt(
  sale: Sale,
  items: SaleItem[],
  opts: ReceiptOpts,
): ReceiptJob {
  const soldAt = completedSaleTime(sale)
  const w = opts.width ?? 32
  const div = '-'.repeat(w)
  const lines: ReceiptLine[] = []

  if (opts.showBrand !== false) {
    lines.push({ text: opts.storeName, align: 'center', bold: true, size: 'large' })
  }
  if (opts.showStoreAddress !== false && opts.storeAddress) lines.push({ text: opts.storeAddress, align: 'center' })
  if (opts.showStorePhone !== false && opts.storePhone) lines.push({ text: opts.storePhone, align: 'center' })
  if (opts.header) lines.push({ text: opts.header, align: 'center' })
  if (!opts.compact) lines.push({ text: '' })
  lines.push({ text: div })
  lines.push({ text: `No  : ${sale.number}` })
  lines.push({ text: `Tgl : ${formatDateTime(soldAt)}` })
  if (opts.showCashierName !== false && opts.cashierName) lines.push({ text: `Kasir: ${opts.cashierName}` })
  if (opts.showCustomerName !== false && sale.customer_name) lines.push({ text: `Pelanggan: ${sale.customer_name}` })
  lines.push({ text: div })

  for (const it of items) {
    if (it.origin === 'manual') lines.push({ text: '[Input manual]' })
    lines.push({ text: opts.oneLine ? it.name_snapshot.slice(0, w) : it.name_snapshot })
    try {
      const modifiers = JSON.parse(it.modifiers_snapshot || '[]') as { option_name?: string }[]
      if (modifiers.length) lines.push({ text: `  Variasi: ${modifiers.map((modifier) => modifier.option_name).filter(Boolean).join(', ')}` })
    } catch { /* Legacy item has no parseable modifier snapshot; preserve receipt printing. */ }
    lines.push({
      text: row(`  ${it.qty} x ${receiptAmount(it.price_snapshot + (it.modifier_total_snapshot ?? 0))}`, receiptAmount(it.line_total), w),
    })
  }

  lines.push({ text: div })
  lines.push({ text: row('Subtotal', receiptAmount(sale.subtotal), w) })
  if (opts.showDiscount !== false && sale.discount > 0) {
    lines.push({ text: row('Diskon', `-${receiptAmount(sale.discount)}`, w) })
  }
  if (opts.showTax !== false && sale.tax > 0) lines.push({ text: row('Pajak', receiptAmount(sale.tax), w) })
  lines.push({ text: row('TOTAL', receiptAmount(sale.total), w), bold: true })
  if (opts.showPaymentMethod !== false) {
    lines.push({ text: row(PAY_LABEL[sale.payment_method] ?? 'Bayar', receiptAmount(sale.paid), w) })
    if (sale.payment_method === 'mixed') {
      const allocated = settledTenderAmounts(sale) ? parsePaymentAllocations(sale.payment_allocations) : null
      if (allocated) for (const tender of allocated) {
        const label = tender.method === 'cash' ? 'Tunai diterima' : PAY_LABEL[tender.method]
        lines.push({ text: row(`  ${label}`, receiptAmount(tender.amount), w) })
      }
      else lines.push({ text: '  Alokasi metode tidak tersedia' })
    }
  }
  if (sale.change_due > 0) {
    lines.push({ text: row('Kembali', receiptAmount(sale.change_due), w) })
  }
  lines.push({ text: div })
  if (opts.footer) lines.push({ text: opts.footer, align: 'center' })
  lines.push({ text: 'Terima kasih', align: 'center' })

  return { title: `Struk ${sale.number}`, lines, logo: opts.logo }
}

function modifierLabel(snapshot: string): string {
  try {
    const modifiers = JSON.parse(snapshot || '[]') as { option_name?: string }[]
    return modifiers.map((modifier) => modifier.option_name).filter((name): name is string => !!name).join(', ')
  } catch {
    return ''
  }
}

/** Laporan tutup sesi yang dicetak setelah sesi berhasil ditutup. */
export function buildSessionCloseReceipt(input: SessionCloseReceiptInput): ReceiptJob {
  const width = input.width ?? 32
  const divider = '-'.repeat(width)
  const lines: ReceiptLine[] = [
    { text: input.storeName, align: 'center', bold: true, size: 'large' },
    { text: 'LAPORAN TUTUP KASIR', align: 'center', bold: true },
  ]
  if (input.header) lines.push({ text: input.header, align: 'center' })
  lines.push(
    { text: divider },
    { text: `ID Sesi: ${input.sessionId.slice(0, 12)}` },
    { text: `Buka : ${formatDateTime(input.openedAt)}` },
    { text: `Tutup: ${formatDateTime(input.closedAt)}` },
    { text: `Kasir sesi: ${input.cashierName?.trim() || '-'}` },
    { text: divider },
    { text: 'PEMASUKAN PER METODE', bold: true },
  )

  if (input.summary.paymentBreakdown.length) {
    for (const payment of input.summary.paymentBreakdown) {
      const label = PAY_LABEL[payment.method] ?? payment.method
      lines.push({ text: row(`${label} (${payment.orders})`, receiptAmount(payment.total), width) })
    }
  } else {
    lines.push({ text: 'Belum ada penjualan.' })
  }

  lines.push(
    { text: divider },
    { text: row('Jumlah pesanan', String(input.summary.salesCount), width) },
    { text: row('Omzet selesai', receiptAmount(input.summary.salesTotal), width) },
    { text: row(`Void (${input.summary.voidCount})`, receiptAmount(input.summary.voidTotal), width) },
  )
  if (input.refundsComplete && input.summary.legacyRefundCount > 0) {
    lines.push({ text: row(`Refund lama (${input.summary.legacyRefundCount})`, receiptAmount(input.summary.refundTotal), width) })
  }
  lines.push(
    { text: row('Penjualan bersih', input.refundsComplete ? receiptAmount(input.summary.netSales) : 'Belum final', width), bold: true },
    { text: divider },
    { text: 'RINGKASAN KAS', bold: true },
    { text: row('Modal awal', receiptAmount(input.summary.openingCash), width) },
    { text: row('+ Tunai diterima', receiptAmount(input.summary.cashSales), width) },
    ...(input.summary.manualIn ? [{ text: row('+ Kas masuk manual', receiptAmount(input.summary.manualIn), width) }] : []),
    ...(input.summary.manualOut ? [{ text: row('- Kas keluar manual', receiptAmount(input.summary.manualOut), width) }] : []),
    ...(input.summary.cashRefunds ? [{ text: row('- Refund tunai', receiptAmount(input.summary.cashRefunds), width) }] : []),
    ...(input.summary.cashVoidReturns ? [{ text: row('- Kas kembali Void', receiptAmount(input.summary.cashVoidReturns), width) }] : []),
    ...(input.summary.cashReturnedTotal > input.summary.cashVoidReturns ? [{ text: row('Koreksi setelah tutup', receiptAmount(input.summary.cashReturnedTotal - input.summary.cashVoidReturns), width) }] : []),
    { text: row('Kas diharapkan', receiptAmount(input.summary.expectedCash), width), bold: true },
    { text: row('Kas dihitung', receiptAmount(input.countedCash), width) },
    { text: row('Selisih', receiptAmount(input.difference), width), bold: true },
    { text: divider },
    { text: 'PRODUK TERJUAL', bold: true },
  )

  if (input.summary.productBreakdown.length) {
    for (const product of input.summary.productBreakdown) {
      lines.push({ text: `${product.quantity} x ${product.name}` })
      const modifiers = modifierLabel(product.modifiersSnapshot)
      if (modifiers) lines.push({ text: `  Variasi: ${modifiers}` })
      lines.push({ text: row('', receiptAmount(product.total), width) })
    }
  } else {
    lines.push({ text: 'Belum ada produk terjual.' })
  }

  if (!input.refundsComplete) {
    lines.push({ text: divider }, { text: 'LAPORAN SEMENTARA: verifikasi server belum selesai.' })
  }
  if (input.cashReconciliationComplete === false) {
    lines.push({ text: divider }, { text: 'PERHATIAN: rekonsiliasi kas masih sementara.' })
  }
  if (input.pendingSync) {
    lines.push({ text: divider }, { text: 'SALINAN LOKAL - BELUM TERSINKRON' })
  }
  if (input.footer) lines.push({ text: input.footer, align: 'center' })
  lines.push({ text: 'Terima kasih', align: 'center' })

  return { title: `Laporan tutup kasir ${input.sessionId.slice(0, 8)}`, lines, logo: input.logo }
}
