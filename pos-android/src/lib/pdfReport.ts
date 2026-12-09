import { saveOrShare } from './download'
import { formatDateTime } from './datetime'
import type { DateRange } from './dateRange'
import type { DatedSale } from '@/repositories/sale.repo'
import type { SaleItem } from '@/db/types'
import { parsePaymentAllocations, settledTenderAmounts } from '@/services/paymentAllocations'
import type { MonthlyReportResponse } from '@/services/api/client'

const encoder = new TextEncoder()

const PAGE_WIDTH = 595
const PAGE_HEIGHT = 842
const CONTENT_LEFT = 40
const CONTENT_WIDTH = PAGE_WIDTH - CONTENT_LEFT * 2
const CONTENT_BOTTOM = 790
const FOOTER_TOP = 807

type PdfColor = readonly [number, number, number]
type PdfFont = 'F1' | 'F2'

const COLORS = {
  ink: [0.12, 0.17, 0.14] as PdfColor,
  muted: [0.39, 0.45, 0.41] as PdfColor,
  darkGreen: [0.08, 0.20, 0.15] as PdfColor,
  green: [0.22, 0.52, 0.34] as PdfColor,
  paleGreen: [0.92, 0.96, 0.92] as PdfColor,
  surface: [0.97, 0.98, 0.97] as PdfColor,
  line: [0.84, 0.88, 0.85] as PdfColor,
  white: [1, 1, 1] as PdfColor,
  softWhite: [0.88, 0.93, 0.89] as PdfColor,
  amber: [0.99, 0.96, 0.87] as PdfColor,
  amberInk: [0.43, 0.32, 0.10] as PdfColor,
  red: [0.67, 0.20, 0.18] as PdfColor,
  paleRed: [0.99, 0.92, 0.91] as PdfColor,
} as const

function displayText(value: string): string {
  return value
    .replaceAll('Rp', 'IDR ')
    .replace(/[\u2010-\u2015\u2212]/g, '-')
    .replace(/[\u2022\u00b7]/g, '-')
    .replace(/[^\x20-\x7e]/g, '?')
}

function pdfText(value: string): string {
  return displayText(value)
    .replaceAll('\\', '\\\\')
    .replaceAll('(', '\\(')
    .replaceAll(')', '\\)')
}

function amount(value: number): string {
  return `IDR ${Math.round(value).toLocaleString('en-US')}`
}

function paymentLabel(raw: string): string {
  const labels: Record<string, string> = {
    cash: 'Tunai', tunai: 'Tunai', qris: 'QRIS', transfer: 'Transfer',
    edc: 'EDC', mixed: 'Pembayaran campuran', split: 'Pembayaran campuran',
  }
  return labels[raw.trim().toLowerCase()] ?? (raw.trim() || 'Tidak dicatat')
}

function paymentOrder(label: string): number {
  const order = ['Tunai', 'QRIS', 'Transfer', 'EDC', 'Pembayaran campuran']
  const index = order.indexOf(label)
  return index < 0 ? order.length : index
}

function fontWidthUnits(character: string, bold: boolean): number {
  if (character === ' ') return 278
  if (/[ilI.,'`:;!|]/.test(character)) return bold ? 278 : 222
  if (/[mwMW@%&]/.test(character)) return bold ? 850 : 800
  if (/[A-Z]/.test(character)) return bold ? 650 : 620
  if (/[0-9]/.test(character)) return 556
  if (/[a-z]/.test(character)) return /[fjrt]/.test(character) ? 330 : 520
  return 333
}

function textWidth(value: string, size: number, bold: boolean): number {
  return [...displayText(value)].reduce((total, character) => total + fontWidthUnits(character, bold), 0) * size / 1000
}

function wrapText(value: string, maxWidth: number, size: number, bold = false): string[] {
  const words = displayText(value).trim().split(/\s+/).filter(Boolean)
  const lines: string[] = []
  let line = ''

  const pushLongWord = (word: string) => {
    let part = ''
    for (const character of word) {
      if (part && textWidth(`${part}${character}`, size, bold) > maxWidth) {
        lines.push(part)
        part = character
      } else part += character
    }
    return part
  }

  for (const word of words) {
    const candidate = line ? `${line} ${word}` : word
    if (textWidth(candidate, size, bold) <= maxWidth) {
      line = candidate
      continue
    }
    if (line) lines.push(line)
    line = textWidth(word, size, bold) <= maxWidth ? word : pushLongWord(word)
  }
  if (line) lines.push(line)
  return lines.length ? lines : ['']
}

function number(value: number): string {
  return Number(value.toFixed(2)).toString()
}

function color(value: PdfColor, operator: 'rg' | 'RG'): string {
  return `${value.map(number).join(' ')} ${operator}`
}

function drawText(
  commands: string[],
  value: string,
  x: number,
  top: number,
  size: number,
  font: PdfFont = 'F1',
  foreground: PdfColor = COLORS.ink,
  align: 'left' | 'right' = 'left',
): void {
  const bold = font === 'F2'
  const width = textWidth(value, size, bold)
  const left = align === 'right' ? x - width : x
  const baseline = PAGE_HEIGHT - top - size
  commands.push(`${color(foreground, 'rg')} BT /${font} ${number(size)} Tf 1 0 0 1 ${number(left)} ${number(baseline)} Tm (${pdfText(value)}) Tj ET`)
}

function drawRect(
  commands: string[],
  x: number,
  top: number,
  width: number,
  height: number,
  fill: PdfColor,
  stroke?: PdfColor,
): void {
  const y = PAGE_HEIGHT - top - height
  commands.push(`${color(fill, 'rg')} ${number(x)} ${number(y)} ${number(width)} ${number(height)} re f`)
  if (stroke) commands.push(`${color(stroke, 'RG')} 0.7 w ${number(x)} ${number(y)} ${number(width)} ${number(height)} re S`)
}

function drawLine(commands: string[], x1: number, top: number, x2: number, foreground = COLORS.line): void {
  const y = PAGE_HEIGHT - top
  commands.push(`${color(foreground, 'RG')} 0.65 w ${number(x1)} ${number(y)} m ${number(x2)} ${number(y)} l S`)
}

interface ReportHeader {
  storeName: string
  rangeLabel: string
  createdAt: string
  title?: string
  sessionDetails?: string[]
}

class ReportCanvas {
  readonly pages: string[][] = []
  y = 0
  private readonly header: ReportHeader

  constructor(header: ReportHeader) {
    this.header = header
    this.newPage()
  }

  get current(): string[] {
    return this.pages[this.pages.length - 1]
  }

  newPage(): void {
    const commands: string[] = []
    this.pages.push(commands)
    drawRect(commands, 0, 0, PAGE_WIDTH, 112, COLORS.darkGreen)
    drawRect(commands, 0, 109, PAGE_WIDTH, 3, COLORS.green)
    drawText(commands, 'POSIR - POS KASIR PINTAR', CONTENT_LEFT, 16, 8.5, 'F2', COLORS.softWhite)
    drawText(commands, this.header.title ?? 'Laporan transaksi', CONTENT_LEFT, 31, 20, 'F2', COLORS.white)

    const storeLines = wrapText(this.header.storeName || 'Toko aktif', CONTENT_WIDTH, 10.5, true)
    drawText(commands, storeLines[0], CONTENT_LEFT, 60, 10.5, 'F2', COLORS.white)
    let metaTop = 78
    if (storeLines.length > 1) {
      drawText(commands, storeLines[1], CONTENT_LEFT, 73, 9, 'F2', COLORS.white)
      metaTop = 88
    }
    const rangeLines = wrapText(`Periode: ${this.header.rangeLabel}`, CONTENT_WIDTH, 8.5)
    drawText(commands, rangeLines[0], CONTENT_LEFT, metaTop, 8.5, 'F1', COLORS.softWhite)
    if (rangeLines.length > 1) drawText(commands, rangeLines[1], CONTENT_LEFT, metaTop + 11, 8.5, 'F1', COLORS.softWhite)
    drawText(commands, `Dibuat: ${this.header.createdAt}`, CONTENT_LEFT, 99, 7.5, 'F1', COLORS.softWhite)
    this.y = 126
    for (const detail of this.header.sessionDetails ?? []) {
      const wrapped = wrapText(detail, CONTENT_WIDTH - 20, 8)
      const height = 8 + wrapped.length * 10
      drawRect(commands, CONTENT_LEFT, this.y, CONTENT_WIDTH, height, COLORS.surface, COLORS.line)
      wrapped.forEach((line, index) => drawText(commands, line, CONTENT_LEFT + 10, this.y + 4 + index * 10, 8, 'F1', COLORS.ink))
      this.y += height + 4
    }
  }

  ensureSpace(height: number): boolean {
    if (this.y + height <= CONTENT_BOTTOM) return false
    this.newPage()
    return true
  }

  addFooters(): void {
    const total = this.pages.length
    this.pages.forEach((commands, index) => {
      drawLine(commands, CONTENT_LEFT, FOOTER_TOP, PAGE_WIDTH - CONTENT_LEFT)
      drawText(commands, 'POSIR - Laporan transaksi', CONTENT_LEFT, FOOTER_TOP + 7, 7, 'F1', COLORS.muted)
      drawText(commands, `Halaman ${index + 1} dari ${total}`, PAGE_WIDTH - CONTENT_LEFT, FOOTER_TOP + 7, 7, 'F1', COLORS.muted, 'right')
    })
  }
}

function drawSectionTitle(canvas: ReportCanvas, title: string, detail = ''): void {
  canvas.ensureSpace(27)
  drawText(canvas.current, title, CONTENT_LEFT, canvas.y, 10.5, 'F2', COLORS.darkGreen)
  if (detail) drawText(canvas.current, detail, PAGE_WIDTH - CONTENT_LEFT, canvas.y + 1, 8, 'F1', COLORS.muted, 'right')
  drawLine(canvas.current, CONTENT_LEFT, canvas.y + 17, PAGE_WIDTH - CONTENT_LEFT, COLORS.green)
  canvas.y += 25
}

function drawSummaryCards(canvas: ReportCanvas, values: { completed: number; gross: number; pending: number }): void {
  canvas.ensureSpace(61)
  const gap = 8
  const cardWidth = (CONTENT_WIDTH - gap * 2) / 3
  const cards = [
    { label: 'TRANSAKSI SELESAI', value: `${values.completed}`, fill: COLORS.paleGreen },
    { label: 'PENJUALAN BRUTO', value: amount(values.gross), fill: COLORS.surface },
    { label: 'BELUM SINKRON', value: `${values.pending} transaksi`, fill: values.pending ? COLORS.amber : COLORS.surface },
  ]

  cards.forEach((card, index) => {
    const x = CONTENT_LEFT + index * (cardWidth + gap)
    drawRect(canvas.current, x, canvas.y, cardWidth, 54, card.fill, COLORS.line)
    drawText(canvas.current, card.label, x + 10, canvas.y + 8, 7, 'F2', COLORS.muted)
    const valueSize = textWidth(card.value, 11.5, true) > cardWidth - 20 ? 10 : 11.5
    drawText(canvas.current, card.value, x + 10, canvas.y + 25, valueSize, 'F2', COLORS.ink)
  })
  canvas.y += 62
}

function drawPaymentSummary(
  canvas: ReportCanvas,
  entries: [string, { count: number; total: number }][],
  total: number,
): void {
  const visibleRows = Math.max(entries.length, 1)
  canvas.ensureSpace(25 + 18 + visibleRows * 18 + 19 + 6)
  drawSectionTitle(canvas, 'RINGKASAN METODE PEMBAYARAN')

  const top = canvas.y
  drawRect(canvas.current, CONTENT_LEFT, top, CONTENT_WIDTH, 18, COLORS.surface)
  drawText(canvas.current, 'Metode', CONTENT_LEFT + 10, top + 5, 7.5, 'F2', COLORS.muted)
  drawText(canvas.current, 'Transaksi', CONTENT_LEFT + 355, top + 5, 7.5, 'F2', COLORS.muted, 'right')
  drawText(canvas.current, 'Nilai transaksi', PAGE_WIDTH - CONTENT_LEFT - 10, top + 5, 7.5, 'F2', COLORS.muted, 'right')
  canvas.y += 18

  if (entries.length === 0) {
    drawText(canvas.current, 'Belum ada transaksi selesai pada rentang ini.', CONTENT_LEFT + 10, canvas.y + 5, 8, 'F1', COLORS.muted)
    canvas.y += 18
  } else {
    for (const [method, summary] of entries) {
      drawText(canvas.current, method, CONTENT_LEFT + 10, canvas.y + 5, 8.5, 'F1', COLORS.ink)
      drawText(canvas.current, `${summary.count}`, CONTENT_LEFT + 355, canvas.y + 5, 8.5, 'F1', COLORS.ink, 'right')
      drawText(canvas.current, amount(summary.total), PAGE_WIDTH - CONTENT_LEFT - 10, canvas.y + 5, 8.5, 'F2', COLORS.ink, 'right')
      drawLine(canvas.current, CONTENT_LEFT, canvas.y + 18, PAGE_WIDTH - CONTENT_LEFT)
      canvas.y += 18
    }
  }

  drawRect(canvas.current, CONTENT_LEFT, canvas.y, CONTENT_WIDTH, 19, COLORS.paleGreen)
  drawText(canvas.current, 'Total penjualan selesai', CONTENT_LEFT + 10, canvas.y + 5, 8, 'F2', COLORS.darkGreen)
  drawText(canvas.current, amount(total), PAGE_WIDTH - CONTENT_LEFT - 10, canvas.y + 5, 8.5, 'F2', COLORS.darkGreen, 'right')
  canvas.y += 25
}

function drawDataNotes(canvas: ReportCanvas, pending: number, refundCount: number, refundTotal: number, unknownAllocations: number): void {
  const lines = [
    `Sumber transaksi: data lokal perangkat ini. Server tidak diperiksa ulang saat PDF dibuat.`,
    `Belum tersinkron: ${pending} transaksi${pending ? ' dan ditandai [OFFLINE]' : ''}. Refund termuat: ${refundCount} transaksi, ${amount(refundTotal)}.`,
    `Refund hanya mencakup konfirmasi server yang dimuat di sesi ini. Refund dari perangkat lain mungkin belum tercantum.`,
    `Metode dibagi sesuai alokasi yang tersedia; bagian tunai setelah kembalian.`,
    ...(unknownAllocations ? [`${unknownAllocations} transaksi tidak memiliki alokasi metode valid; nominal tidak ditebak dan butuh audit manual.`] : []),
  ].flatMap((line) => wrapText(line, CONTENT_WIDTH - 20, 7.5))
  const height = 8 + lines.length * 9
  canvas.ensureSpace(height + 5)
  drawRect(canvas.current, CONTENT_LEFT, canvas.y, CONTENT_WIDTH, height, COLORS.amber)
  lines.forEach((line, index) => drawText(canvas.current, line, CONTENT_LEFT + 10, canvas.y + 5 + index * 9, 7.2, 'F1', COLORS.amberInk))
  canvas.y += height + 8
}

function saleStatus(sale: DatedSale): string {
  const status = sale.status === 'completed' ? 'SELESAI' : sale.status === 'void' ? 'VOID / DIBATALKAN' : sale.status.toUpperCase()
  return sale.status === 'completed' && sale.dirty === 1 ? `${status} - OFFLINE` : status
}

function drawStatusBadge(commands: string[], status: string, right: number, top: number): void {
  const width = Math.min(148, Math.max(58, textWidth(status, 7, true) + 14))
  const x = right - width
  const isVoid = status.startsWith('VOID')
  const isOffline = status.includes('OFFLINE')
  const fill = isVoid ? COLORS.paleRed : isOffline ? COLORS.amber : COLORS.paleGreen
  const ink = isVoid ? COLORS.red : isOffline ? COLORS.amberInk : COLORS.darkGreen
  drawRect(commands, x, top, width, 15, fill)
  const labelWidth = textWidth(status, 7, true)
  drawText(commands, status, x + width / 2 + labelWidth / 2, top + 4, 7, 'F2', ink, 'right')
}

function drawItemsHeader(canvas: ReportCanvas): void {
  const top = canvas.y
  drawRect(canvas.current, CONTENT_LEFT, top, CONTENT_WIDTH, 15, COLORS.surface)
  drawText(canvas.current, 'Produk', CONTENT_LEFT + 10, top + 4, 7, 'F2', COLORS.muted)
  drawText(canvas.current, 'Qty', CONTENT_LEFT + 350, top + 4, 7, 'F2', COLORS.muted, 'right')
  drawText(canvas.current, 'Harga', CONTENT_LEFT + 432, top + 4, 7, 'F2', COLORS.muted, 'right')
  drawText(canvas.current, 'Subtotal', PAGE_WIDTH - CONTENT_LEFT - 10, top + 4, 7, 'F2', COLORS.muted, 'right')
  canvas.y += 15
}

function drawSale(canvas: ReportCanvas, sale: DatedSale, items: SaleItem[]): void {
  const grossTenders = sale.payment_method === 'mixed' && settledTenderAmounts(sale)
    ? parsePaymentAllocations(sale.payment_allocations) : null
  const tenderLines = grossTenders
    ? grossTenders.map((item) => `${item.method === 'cash' ? 'Tunai diterima' : paymentLabel(item.method)} ${amount(item.amount)}`)
    : sale.payment_method === 'mixed' ? ['Alokasi tender tidak tersedia'] : []
  const itemRows = items.map((item) => ({
    item,
    lines: wrapText(`${item.origin === 'manual' ? '[Input manual] ' : ''}${item.name_snapshot}`, 270, 7.5),
  }))
  const rowHeights = itemRows.map(({ lines }) => Math.max(15, lines.length * 9 + 4))
  const voidLines = sale.status === 'void' && sale.void_reason
    ? wrapText(`Alasan Void: ${sale.void_reason} · Oleh ${sale.voided_by_name_snapshot ?? 'kasir'} · Disetujui ${sale.void_approver_name_snapshot ?? 'Owner'} · Tunai dikembalikan Rp${Math.max(0, sale.cash_returned_amount ?? 0).toLocaleString('id-ID')}`, CONTENT_WIDTH - 20, 7.2)
    : []
  const blockHeight = 38 + 22 + tenderLines.length * 10 + 15 + rowHeights.reduce((total, height) => total + height, 0) + voidLines.length * 9 + 4
  canvas.ensureSpace(blockHeight)
  const commands = canvas.current
  const top = canvas.y
  drawRect(commands, CONTENT_LEFT, top, CONTENT_WIDTH, 34, COLORS.paleGreen)
  drawText(commands, formatDateTime(sale.sold_at), CONTENT_LEFT + 10, top + 5, 7.8, 'F1', COLORS.muted)
  drawText(commands, sale.number, CONTENT_LEFT + 10, top + 17, 8.5, 'F2', COLORS.darkGreen)
  drawStatusBadge(commands, saleStatus(sale), PAGE_WIDTH - CONTENT_LEFT - 10, top + 9)
  canvas.y += 38

  drawText(commands, `Metode: ${paymentLabel(sale.payment_method)}`, CONTENT_LEFT + 10, canvas.y, 7.8, 'F1', COLORS.ink)
  if (sale.customer_name) drawText(commands, `Pelanggan: ${sale.customer_name}`, CONTENT_LEFT + 190, canvas.y, 7.2, 'F1', COLORS.muted)
  drawText(commands, 'TOTAL', PAGE_WIDTH - CONTENT_LEFT - 10, canvas.y - 1, 6.5, 'F2', COLORS.muted, 'right')
  drawText(commands, amount(sale.total), PAGE_WIDTH - CONTENT_LEFT - 10, canvas.y + 7, 8.5, 'F2', COLORS.darkGreen, 'right')
  drawText(commands, `Dibayar: ${amount(sale.paid)}`, CONTENT_LEFT + 10, canvas.y + 12, 7.2, 'F1', COLORS.muted)
  drawText(commands, `Kembalian: ${amount(sale.change_due)}`, CONTENT_LEFT + 190, canvas.y + 12, 7.2, 'F1', COLORS.muted)
  canvas.y += 22

  for (const line of tenderLines) {
    drawText(commands, line, CONTENT_LEFT + 10, canvas.y, 7.2, 'F1', COLORS.muted)
    canvas.y += 10
  }

  drawItemsHeader(canvas)
  if (itemRows.length === 0) {
    drawText(canvas.current, 'Tidak ada rincian produk tersimpan.', CONTENT_LEFT + 10, canvas.y + 4, 7.5, 'F1', COLORS.muted)
    canvas.y += 16
  }

  for (const [index, { item, lines: productLines }] of itemRows.entries()) {
    const rowHeight = rowHeights[index]
    if (canvas.ensureSpace(rowHeight + 4)) {
      drawText(canvas.current, `Transaksi ${sale.number} - lanjutan`, CONTENT_LEFT, canvas.y, 8.5, 'F2', COLORS.darkGreen)
      canvas.y += 14
      drawItemsHeader(canvas)
    }
    const rowTop = canvas.y
    productLines.forEach((line, lineIndex) => drawText(canvas.current, line, CONTENT_LEFT + 10, rowTop + 3 + lineIndex * 9, 7.5, 'F1', COLORS.ink))
    drawText(canvas.current, `${item.qty}`, CONTENT_LEFT + 350, rowTop + 4, 7.5, 'F1', COLORS.ink, 'right')
    drawText(canvas.current, amount(item.price_snapshot), CONTENT_LEFT + 432, rowTop + 4, 6.5, 'F1', COLORS.ink, 'right')
    drawText(canvas.current, amount(item.line_total), PAGE_WIDTH - CONTENT_LEFT - 10, rowTop + 4, 6.5, 'F2', COLORS.ink, 'right')
    drawLine(canvas.current, CONTENT_LEFT, rowTop + rowHeight, PAGE_WIDTH - CONTENT_LEFT)
    canvas.y += rowHeight
  }
  if (voidLines.length) {
    voidLines.forEach((line, index) => drawText(canvas.current, line, CONTENT_LEFT + 10, canvas.y + 3 + index * 9, 7.2, 'F1', COLORS.red))
    canvas.y += voidLines.length * 9
  }
  canvas.y += 4
}

function drawRefunds(canvas: ReportCanvas, refunds: NonNullable<Parameters<typeof renderSalesPdf>[0]['refunds']>): void {
  if (!refunds.length) return
  drawSectionTitle(canvas, 'RINCIAN REFUND', `${refunds.length} transaksi`)
  const headerTop = canvas.y
  drawRect(canvas.current, CONTENT_LEFT, headerTop, CONTENT_WIDTH, 19, COLORS.surface)
  drawText(canvas.current, 'Waktu', CONTENT_LEFT + 10, headerTop + 6, 7, 'F2', COLORS.muted)
  drawText(canvas.current, 'ID transaksi', CONTENT_LEFT + 184, headerTop + 6, 7, 'F2', COLORS.muted)
  drawText(canvas.current, 'Metode', CONTENT_LEFT + 380, headerTop + 6, 7, 'F2', COLORS.muted)
  drawText(canvas.current, 'Refund', PAGE_WIDTH - CONTENT_LEFT - 10, headerTop + 6, 7, 'F2', COLORS.muted, 'right')
  canvas.y += 19

  for (const refund of refunds) {
    if (canvas.ensureSpace(22)) {
      drawText(canvas.current, 'RINCIAN REFUND - LANJUTAN', CONTENT_LEFT, canvas.y, 8.5, 'F2', COLORS.darkGreen)
      canvas.y += 15
    }
    const time = formatDateTime(Date.parse(refund.refunded_at))
    drawText(canvas.current, time, CONTENT_LEFT + 10, canvas.y + 5, 7.5, 'F1', COLORS.ink)
    drawText(canvas.current, refund.sale_id, CONTENT_LEFT + 184, canvas.y + 5, 7, 'F1', COLORS.ink)
    drawText(canvas.current, paymentLabel(refund.method), CONTENT_LEFT + 380, canvas.y + 5, 7.5, 'F1', COLORS.ink)
    drawText(canvas.current, amount(refund.amount), PAGE_WIDTH - CONTENT_LEFT - 10, canvas.y + 5, 7.5, 'F2', COLORS.ink, 'right')
    drawLine(canvas.current, CONTENT_LEFT, canvas.y + 22, PAGE_WIDTH - CONTENT_LEFT)
    canvas.y += 22
  }
}

function buildPdf(pages: string[][]): Uint8Array {
  const pageCommands = pages.length ? pages : [[]]
  const objects: string[] = []
  const add = (body: string) => { objects.push(body); return objects.length }
  const catalogId = add('')
  const pagesId = add('')
  const regularFontId = add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>')
  const boldFontId = add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>')
  const pageIds: number[] = []

  pageCommands.forEach((commands) => {
    const stream = commands.join('\n')
    const streamId = add(`<< /Length ${encoder.encode(stream).length} >>\nstream\n${stream}\nendstream`)
    const pageId = add(`<< /Type /Page /Parent ${pagesId} 0 R /MediaBox [0 0 ${PAGE_WIDTH} ${PAGE_HEIGHT}] /Resources << /Font << /F1 ${regularFontId} 0 R /F2 ${boldFontId} 0 R >> >> /Contents ${streamId} 0 R >>`)
    pageIds.push(pageId)
  })

  objects[catalogId - 1] = `<< /Type /Catalog /Pages ${pagesId} 0 R >>`
  objects[pagesId - 1] = `<< /Type /Pages /Kids [${pageIds.map((id) => `${id} 0 R`).join(' ')}] /Count ${pageIds.length} >>`

  let document = '%PDF-1.4\n%CARUBRA\n'
  const offsets = [0]
  objects.forEach((body, index) => {
    offsets.push(encoder.encode(document).length)
    document += `${index + 1} 0 obj\n${body}\nendobj\n`
  })
  const xrefOffset = encoder.encode(document).length
  document += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`
  offsets.slice(1).forEach((offset) => { document += `${String(offset).padStart(10, '0')} 00000 n \n` })
  document += `trailer\n<< /Size ${objects.length + 1} /Root ${catalogId} 0 R >>\nstartxref\n${xrefOffset}\n%%EOF`
  return encoder.encode(document)
}

function bytesToBase64(bytes: Uint8Array): string {
  let binary = ''
  for (let offset = 0; offset < bytes.length; offset += 0x8000) {
    binary += String.fromCharCode(...bytes.subarray(offset, Math.min(offset + 0x8000, bytes.length)))
  }
  return btoa(binary)
}

export function renderSalesPdf(input: {
  filename: string
  range: DateRange
  sales: DatedSale[]
  items: SaleItem[]
  storeName: string
  title?: string
  sessionDetails?: string[]
  /** Refund rows confirmed by server during current app session only. */
  refunds?: Pick<import('@/services/api/client').SaleRefundRecord, 'id' | 'sale_id' | 'amount' | 'method' | 'refunded_at'>[]
}): Uint8Array {
  const itemsBySale = new Map<string, SaleItem[]>()
  for (const item of input.items) {
    const list = itemsBySale.get(item.sale_id) ?? []
    list.push(item)
    itemsBySale.set(item.sale_id, list)
  }

  const completed = input.sales.filter((sale) => sale.status === 'completed')
  const grossTotal = completed.reduce((sum, sale) => sum + sale.total, 0)
  const pendingSync = completed.filter((sale) => sale.dirty === 1).length
  const refunds = input.refunds ?? []
  const refundTotal = refunds.reduce((sum, refund) => sum + refund.amount, 0)
  const paymentTotals = new Map<string, { count: number; total: number }>()
  let unknownAllocations = 0
  for (const sale of completed) {
    const allocations = settledTenderAmounts(sale)
    if (!allocations) {
      unknownAllocations++
      const method = 'Tidak teralokasi'
      const current = paymentTotals.get(method) ?? { count: 0, total: 0 }
      current.count += 1
      current.total += sale.total
      paymentTotals.set(method, current)
      continue
    }
    for (const tender of allocations) {
      const method = paymentLabel(tender.method)
      const current = paymentTotals.get(method) ?? { count: 0, total: 0 }
      current.count += 1
      current.total += tender.amount
      paymentTotals.set(method, current)
    }
  }

  const rangeLabel = `${formatDateTime(input.range.from)} - ${formatDateTime(input.range.to)}`
  const canvas = new ReportCanvas({
    storeName: input.storeName || 'Toko aktif',
    rangeLabel,
    createdAt: formatDateTime(Date.now()),
    title: input.title,
    sessionDetails: input.sessionDetails,
  })

  drawSummaryCards(canvas, { completed: completed.length, gross: grossTotal, pending: pendingSync })
  const paymentEntries = [...paymentTotals.entries()].sort(([a], [b]) => paymentOrder(a) - paymentOrder(b) || a.localeCompare(b))
  drawPaymentSummary(canvas, paymentEntries, grossTotal)
  drawDataNotes(canvas, pendingSync, refunds.length, refundTotal, unknownAllocations)
  drawSectionTitle(canvas, 'RINCIAN TRANSAKSI', `${input.sales.length} transaksi`)

  if (!input.sales.length) {
    canvas.ensureSpace(42)
    drawRect(canvas.current, CONTENT_LEFT, canvas.y, CONTENT_WIDTH, 36, COLORS.surface, COLORS.line)
    drawText(canvas.current, 'Tidak ada transaksi pada rentang ini.', CONTENT_LEFT + 12, canvas.y + 12, 8.5, 'F1', COLORS.muted)
    canvas.y += 46
  } else {
    for (const sale of input.sales) drawSale(canvas, sale, itemsBySale.get(sale.id) ?? [])
  }

  drawRefunds(canvas, refunds)
  canvas.addFooters()
  return buildPdf(canvas.pages)
}

export async function exportSalesPdf(input: Parameters<typeof renderSalesPdf>[0]): Promise<void> {
  await saveOrShare(input.filename, bytesToBase64(renderSalesPdf(input)), 'application/pdf')
}

function drawMonthlySummary(canvas: ReportCanvas, report: MonthlyReportResponse, pending: { count: number; gross: number }): void {
  canvas.ensureSpace(122)
  const summary = report.summary
  const primaryHeight = 48
  drawRect(canvas.current, CONTENT_LEFT, canvas.y, CONTENT_WIDTH, primaryHeight, COLORS.paleGreen, COLORS.line)
  drawText(canvas.current, 'PENJUALAN BERSIH', CONTENT_LEFT + 12, canvas.y + 8, 7.5, 'F2', COLORS.darkGreen)
  drawText(canvas.current, amount(summary.net), CONTENT_LEFT + 12, canvas.y + 22, 16, 'F2', COLORS.darkGreen)
  canvas.y += primaryHeight + 8

  const cards = [
    ['TOTAL PENJUALAN', amount(summary.gross)],
    ['REFUND TERCATAT', amount(summary.refunds_confirmed)],
    ['TRANSAKSI SELESAI', String(summary.completed_orders)],
    ['VOID', `${summary.void_count} · ${amount(summary.void_total)}`],
    ['ARUS KAS BERSIH', amount(report.cashflow.net)],
    ['MENUNGGU SINKRON', `${pending.count} · ${amount(pending.gross)}`],
  ]
  const gap = 7
  const width = (CONTENT_WIDTH - gap * 2) / 3
  cards.forEach(([label, value], index) => {
    const column = index % 3
    const row = Math.floor(index / 3)
    const x = CONTENT_LEFT + column * (width + gap)
    const top = canvas.y + row * 31
    drawRect(canvas.current, x, top, width, 27, index === 5 && pending.count ? COLORS.amber : COLORS.surface, COLORS.line)
    drawText(canvas.current, label, x + 6, top + 4, 5.6, 'F2', COLORS.muted)
    const valueSize = textWidth(value, 7.6, true) > width - 12 ? 6.2 : 7.6
    drawText(canvas.current, value, x + 6, top + 14, valueSize, 'F2', COLORS.ink)
  })
  canvas.y += 67
}

function drawMonthlyDailyRows(canvas: ReportCanvas, rows: MonthlyReportResponse['daily']): void {
  const drawHeader = () => {
    const top = canvas.y
    drawRect(canvas.current, CONTENT_LEFT, top, CONTENT_WIDTH, 18, COLORS.surface)
    drawText(canvas.current, 'Tanggal', CONTENT_LEFT + 8, top + 5, 6.5, 'F2', COLORS.muted)
    drawText(canvas.current, 'Selesai', CONTENT_LEFT + 137, top + 5, 6.5, 'F2', COLORS.muted, 'right')
    drawText(canvas.current, 'Penjualan', CONTENT_LEFT + 245, top + 5, 6.5, 'F2', COLORS.muted, 'right')
    drawText(canvas.current, 'Refund', CONTENT_LEFT + 350, top + 5, 6.5, 'F2', COLORS.muted, 'right')
    drawText(canvas.current, 'Bersih', CONTENT_LEFT + 455, top + 5, 6.5, 'F2', COLORS.muted, 'right')
    drawText(canvas.current, 'Void', PAGE_WIDTH - CONTENT_LEFT - 8, top + 5, 6.5, 'F2', COLORS.muted, 'right')
    canvas.y += 18
  }

  drawSectionTitle(canvas, 'RINCIAN HARIAN', `${rows.length} hari`)
  if (!rows.length) {
    drawText(canvas.current, 'Tidak ada data harian pada periode ini.', CONTENT_LEFT + 8, canvas.y + 5, 8, 'F1', COLORS.muted)
    canvas.y += 18
    return
  }
  drawHeader()
  for (const row of rows) {
    if (canvas.ensureSpace(22)) drawHeader()
    const top = canvas.y
    drawText(canvas.current, row.date, CONTENT_LEFT + 8, top + 6, 6.7, 'F1', COLORS.ink)
    drawText(canvas.current, String(row.completed_orders), CONTENT_LEFT + 137, top + 6, 6.7, 'F1', COLORS.ink, 'right')
    drawText(canvas.current, amount(row.gross), CONTENT_LEFT + 245, top + 6, 6.7, 'F1', COLORS.ink, 'right')
    drawText(canvas.current, amount(row.refunds_confirmed), CONTENT_LEFT + 350, top + 6, 6.7, 'F1', COLORS.ink, 'right')
    drawText(canvas.current, amount(row.net), CONTENT_LEFT + 455, top + 6, 6.7, 'F2', COLORS.darkGreen, 'right')
    drawText(canvas.current, String(row.void_count), PAGE_WIDTH - CONTENT_LEFT - 8, top + 6, 6.7, 'F1', COLORS.ink, 'right')
    drawLine(canvas.current, CONTENT_LEFT, top + 21, PAGE_WIDTH - CONTENT_LEFT)
    canvas.y += 22
  }
  canvas.y += 6
}

function drawMonthlyBreakdown(canvas: ReportCanvas, report: MonthlyReportResponse): void {
  drawSectionTitle(canvas, 'METODE PEMBAYARAN', `${report.payment_mix.length} metode`)
  if (!report.payment_mix.length) {
    drawText(canvas.current, 'Belum ada alokasi pembayaran untuk periode ini.', CONTENT_LEFT + 8, canvas.y + 4, 8, 'F1', COLORS.muted)
    canvas.y += 18
  } else {
    for (const item of report.payment_mix) {
      if (canvas.ensureSpace(20)) drawSectionTitle(canvas, 'METODE PEMBAYARAN · LANJUTAN')
      drawText(canvas.current, paymentLabel(item.method), CONTENT_LEFT + 8, canvas.y + 4, 8, 'F1', COLORS.ink)
      drawText(canvas.current, `${item.count} alokasi`, CONTENT_LEFT + 330, canvas.y + 4, 7.5, 'F1', COLORS.muted, 'right')
      drawText(canvas.current, amount(item.total), PAGE_WIDTH - CONTENT_LEFT - 8, canvas.y + 4, 8, 'F2', COLORS.ink, 'right')
      drawLine(canvas.current, CONTENT_LEFT, canvas.y + 17, PAGE_WIDTH - CONTENT_LEFT)
      canvas.y += 19
    }
  }

  canvas.y += 7
  drawSectionTitle(canvas, 'ARUS KAS · TERPISAH DARI PENJUALAN')
  const cashflow = report.cashflow
  const cashLines = [
    `Pemasukan kas ${amount(cashflow.income)}`,
    `Pengeluaran kas ${amount(cashflow.expense)}`,
    `Arus kas bersih ${amount(cashflow.net)}`,
  ]
  canvas.ensureSpace(43)
  cashLines.forEach((line, index) => drawText(canvas.current, line, CONTENT_LEFT + 8, canvas.y + index * 12 + 3, 8, index === 2 ? 'F2' : 'F1', index === 2 ? COLORS.darkGreen : COLORS.ink))
  canvas.y += 41
}

export function renderMonthlyReportPdf(input: {
  storeName: string
  report: MonthlyReportResponse
  localPending: { count: number; gross: number }
  source?: 'server' | 'device'
}): Uint8Array {
  const report = input.report
  const from = new Date(`${report.period.from}T00:00:00`)
  const to = new Date(`${report.period.to}T00:00:00`)
  const rangeLabel = `${from.toLocaleDateString('id-ID')} – ${to.toLocaleDateString('id-ID')}`
  const canvas = new ReportCanvas({
    storeName: input.storeName,
    rangeLabel,
    createdAt: report.generated_at ? formatDateTime(Date.parse(report.generated_at)) : formatDateTime(Date.now()),
    title: 'Ringkasan laporan bulanan',
    sessionDetails: [
      input.source === 'device'
        ? `Laporan sementara dihitung dari data perangkat${report.period.timezone ? ` · zona waktu ${report.period.timezone}` : ''}; belum diverifikasi server.`
        : `Data penjualan berasal dari server${report.period.timezone ? ` · zona waktu ${report.period.timezone}` : ''}.`,
      'Void tidak masuk total penjualan. Refund tercatat dikurangkan dari total penjualan untuk memperoleh penjualan bersih.',
      input.localPending.count ? `${input.localPending.count} transaksi lokal (${amount(input.localPending.gross)}) masih menunggu sinkronisasi dan belum masuk angka server.` : 'Tidak ada transaksi lokal yang menunggu sinkronisasi.',
    ],
  })
  drawMonthlySummary(canvas, report, input.localPending)
  drawMonthlyDailyRows(canvas, report.daily)
  drawMonthlyBreakdown(canvas, report)
  canvas.addFooters()
  return buildPdf(canvas.pages)
}

export async function exportMonthlyReportPdf(input: {
  filename: string
  storeName: string
  report: MonthlyReportResponse
  localPending: { count: number; gross: number }
  source?: 'server' | 'device'
}): Promise<void> {
  await saveOrShare(input.filename, bytesToBase64(renderMonthlyReportPdf(input)), 'application/pdf')
}
