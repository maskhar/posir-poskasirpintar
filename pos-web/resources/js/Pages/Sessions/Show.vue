<script setup lang="ts">
import { computed } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { ArrowLeft, Download, Printer } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import Button from '@/Components/ui/Button.vue'
import Card from '@/Components/ui/Card.vue'
import Badge from '@/Components/ui/Badge.vue'
import StatTile from '@/Components/StatTile.vue'
import { formatDateTime, formatNumber, formatRupiah } from '@/lib/utils'
import type { CashierSession, Sale } from '@/types'

interface SessionTransaction extends Sale {
  void_audit?: {
    reason: string
    actor_name_snapshot: string
    approver_name_snapshot: string | null
    approval_method: string | null
    voided_at: string | number | null
    cash_returned_amount?: number
  } | null
  items: Array<{
    id: string
    name_snapshot: string
    qty: number
    price_snapshot: number
    line_total: number
    origin: 'manual' | 'catalog' | string
  }>
}

interface VoidRow {
  id: string
  sale_id: string
  reason: string
  actor_name_snapshot: string
  approver_name_snapshot: string | null
  approval_method: string | null
  voided_at: string | number | null
  amount: number
  cash_returned_amount?: number
  message?: string
}

interface RefundRow {
  id: string
  sale_number?: string
  amount: number
  method: string
  reason: string
  actor_name_snapshot: string
  refunded_at: number
}

const props = defineProps<{
  session: CashierSession
  summary: {
    orders_count: number
    revenue: number
    expected_cash: number
    counted_cash: number | null
    difference: number | null
    payment_methods: Record<string, number>
    void_count?: number
    void_total?: number
  }
  transactions: SessionTransaction[]
  voids?: VoidRow[]
  refunds: RefundRow[]
  is_final: boolean
  report_pdf_url: string | null
  post_close_void_corrections?: Array<Pick<VoidRow, 'sale_id' | 'amount' | 'cash_returned_amount' | 'voided_at' | 'reason' | 'message'>>
}>()

const PAYMENT_LABELS: Record<string, string> = {
  cash: 'Tunai',
  qris: 'QRIS',
  transfer: 'Transfer',
  card: 'Kartu',
  edc: 'EDC',
  mixed: 'Campuran',
}

const differenceTone = computed(() => {
  if (props.summary.difference === null || props.summary.difference === 0) return 'text-ink'
  return props.summary.difference > 0 ? 'text-success' : 'text-danger'
})

const postCloseVoids = computed(() => {
  if (props.post_close_void_corrections) {
    return {
      count: props.post_close_void_corrections.length,
      amount: props.post_close_void_corrections.reduce((sum, row) => sum + row.amount, 0),
      cashReturned: props.post_close_void_corrections.reduce((sum, row) => sum + (row.cash_returned_amount ?? 0), 0),
      corrections: props.post_close_void_corrections,
    }
  }
  const closedAt = props.session.closed_at
  if (closedAt === null) return { count: 0, amount: 0, cashReturned: 0, corrections: [] as VoidRow[] }

  const voidRows = props.transactions.reduce<VoidRow[]>((rows, sale) => {
    const voidAt = sale.void_audit?.voided_at
    const voidMs = typeof voidAt === 'number' ? voidAt : voidAt ? Date.parse(voidAt) : NaN
    if (sale.status !== 'void' || !Number.isFinite(voidMs) || voidMs <= closedAt || !sale.void_audit) return rows
    rows.push({
      id: sale.id,
      sale_id: sale.id,
      amount: sale.total,
      reason: sale.void_audit.reason,
      actor_name_snapshot: sale.void_audit.actor_name_snapshot,
      approver_name_snapshot: sale.void_audit.approver_name_snapshot,
      approval_method: sale.void_audit.approval_method,
      voided_at: sale.void_audit.voided_at,
      cash_returned_amount: sale.void_audit.cash_returned_amount,
    })
    return rows
  }, [])

  return {
    count: voidRows.length,
    amount: voidRows.reduce((sum, row) => sum + row.amount, 0),
    cashReturned: voidRows.reduce((sum, row) => sum + (row.cash_returned_amount ?? 0), 0),
    corrections: voidRows,
  }
})

const sessionVoids = computed<VoidRow[]>(() => props.voids ?? props.transactions.flatMap((sale) => {
  if (!sale.void_audit) return []
  return [{
    id: sale.id,
    sale_id: sale.id,
    amount: sale.total,
    reason: sale.void_audit.reason,
    actor_name_snapshot: sale.void_audit.actor_name_snapshot,
    approver_name_snapshot: sale.void_audit.approver_name_snapshot,
    approval_method: sale.void_audit.approval_method,
    voided_at: sale.void_audit.voided_at,
    cash_returned_amount: sale.void_audit.cash_returned_amount,
  }]
}))

function saleNumberFor(saleId: string): string {
  return props.transactions.find((sale) => sale.id === saleId)?.number ?? saleId
}

function formatTimestamp(value: string | number | null | undefined): string {
  const milliseconds = typeof value === 'number' ? value : value ? Date.parse(value) : null
  return formatDateTime(milliseconds)
}

function approvalLabel(method: string | null | undefined): string {
  if (method === 'owner_confirmation') return 'Konfirmasi Owner'
  if (method === 'owner_password') return 'Password Owner'
  return method ?? 'Tidak dicatat'
}

function tenderDetails(sale: SessionTransaction): string {
  const allocations = sale.payment_allocations
  if (!Array.isArray(allocations) || allocations.length === 0) {
    return sale.payment_method === 'mixed' ? 'Rincian pembayaran campuran belum tersedia' : ''
  }
  const gross = allocations.reduce((sum, row) => sum + row.amount, 0)
  const cash = allocations.filter((row) => row.method === 'cash').reduce((sum, row) => sum + row.amount, 0)
  const nonCash = allocations.filter((row) => row.method !== 'cash').reduce((sum, row) => sum + row.amount, 0)
  if (allocations.length < 2 || allocations.some((row) => !['cash', 'qris', 'transfer', 'edc'].includes(row.method)
      || !Number.isSafeInteger(row.amount) || row.amount <= 0)
    || new Set(allocations.map((row) => row.method)).size !== allocations.length
    || !Number.isSafeInteger(gross) || gross !== sale.paid || cash < sale.change_due
    || nonCash > sale.total
    || sale.change_due !== Math.max(0, sale.paid - sale.total)) {
    return 'Rincian pembayaran belum dapat diverifikasi'
  }
  return allocations.map(({ method, amount }) =>
    `${PAYMENT_LABELS[method] ?? method} ${formatRupiah(method === 'cash' ? amount - sale.change_due : amount)}`,
  ).join(' · ')
}

function print(mode: 'receipt' | 'report') {
  document.body.dataset.printMode = mode
  window.addEventListener('afterprint', () => { delete document.body.dataset.printMode }, { once: true })
  window.print()
}
</script>

<template>
  <AppLayout title="Laporan sesi kasir" :subtitle="`${session.opened_by ?? 'Kasir'} · ${formatDateTime(session.opened_at)}`">
    <template #actions>
      <Button as="link" :href="route('sessions.index')" variant="ghost" size="sm">
        <ArrowLeft class="size-4" aria-hidden="true" /> Kembali
      </Button>
      <Button variant="outline" size="sm" @click="print('receipt')">
        <Printer class="size-4" aria-hidden="true" /> Cetak struk tutup
      </Button>
      <Button v-if="report_pdf_url" as="a" :href="report_pdf_url" variant="primary" size="sm">
        <Download class="size-4" aria-hidden="true" /> Unduh PDF
      </Button>
    </template>

    <div id="session-report" class="space-y-5">
      <div v-if="!is_final" class="report-only rounded-2xl border border-warning/30 bg-warning/5 p-4 text-sm text-ink">
        <p class="font-semibold">Laporan belum final</p>
        <p class="mt-1 text-ink-muted">Sebagian data masih lokal atau belum tersinkron ke server. Cocokkan kembali setelah perangkat online.</p>
      </div>

      <section class="report-only space-y-5" aria-label="Laporan sesi lengkap">
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
          <StatTile label="Transaksi selesai" :value="formatNumber(summary.orders_count)" />
          <StatTile label="Omzet sesi" :value="formatRupiah(summary.revenue)" />
          <StatTile label="Kas seharusnya" :value="formatRupiah(summary.expected_cash)" />
          <StatTile label="Kas dihitung" :value="summary.counted_cash === null ? 'Belum dicatat' : formatRupiah(summary.counted_cash)" />
        </div>

        <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_20rem]">
          <Card title="Pemasukan per metode" description="Nilai dihitung dari transaksi pada sesi ini.">
            <dl class="grid gap-3 sm:grid-cols-2">
              <div v-for="(value, method) in summary.payment_methods" :key="method" class="flex items-center justify-between gap-3 rounded-xl bg-surface-sunken px-4 py-3">
                <dt class="text-sm text-ink-muted">{{ PAYMENT_LABELS[method] ?? method }}</dt>
                <dd class="font-semibold tabular-nums text-ink">{{ formatRupiah(value) }}</dd>
              </div>
            </dl>
          </Card>

          <Card title="Rekonsiliasi kas">
            <dl class="space-y-3 text-sm">
              <div class="flex justify-between gap-3"><dt class="text-ink-muted">Modal awal</dt><dd class="tabular-nums text-ink">{{ formatRupiah(session.opening_cash) }}</dd></div>
              <div class="flex justify-between gap-3"><dt class="text-ink-muted">Kas seharusnya</dt><dd class="tabular-nums text-ink">{{ formatRupiah(summary.expected_cash) }}</dd></div>
              <div class="flex justify-between gap-3"><dt class="text-ink-muted">Kas aktual</dt><dd class="tabular-nums text-ink">{{ summary.counted_cash === null ? '—' : formatRupiah(summary.counted_cash) }}</dd></div>
              <div class="flex justify-between gap-3 border-t border-border pt-3"><dt class="font-medium text-ink">Selisih</dt><dd class="font-semibold tabular-nums" :class="differenceTone">{{ summary.difference === null ? '—' : formatRupiah(summary.difference) }}</dd></div>
            </dl>
          </Card>
        </div>

        <div v-if="postCloseVoids.count" class="rounded-2xl border border-warning/30 bg-warning/5 p-4 text-sm">
          <p class="font-semibold text-ink">Ada Void setelah sesi ditutup</p>
          <p class="mt-1 text-ink-muted">
            {{ formatNumber(postCloseVoids.count) }} transaksi di-Void · total nilai transaksi {{ formatRupiah(postCloseVoids.amount) }}.
            Pengembalian tunai setelah tutup {{ formatRupiah(postCloseVoids.cashReturned) }}. Transaksi asal tetap tercatat; snapshot kas saat tutup tidak berubah.
          </p>
          <ul v-if="postCloseVoids.corrections.length" class="mt-3 space-y-2 border-t border-warning/20 pt-3 text-xs text-ink-muted">
            <li v-for="correction in postCloseVoids.corrections" :key="correction.sale_id" class="flex flex-wrap justify-between gap-2">
              <span>{{ saleNumberFor(correction.sale_id) }} · {{ formatTimestamp(correction.voided_at) }} · {{ correction.reason }}</span>
              <span>Kas dikembalikan {{ formatRupiah(correction.cash_returned_amount ?? 0) }}</span>
            </li>
          </ul>
        </div>

        <Card v-if="sessionVoids.length" title="Riwayat Void sesi" :description="`${formatNumber(summary.void_count ?? sessionVoids.length)} transaksi · nilai transaksi ${formatRupiah(summary.void_total ?? sessionVoids.reduce((sum, row) => sum + row.amount, 0))}`">
          <ul class="divide-y divide-border">
            <li v-for="voidRow in sessionVoids" :key="voidRow.id" class="py-3 first:pt-0 last:pb-0">
              <div class="flex flex-wrap justify-between gap-2 text-sm">
                <span class="font-medium text-ink">{{ saleNumberFor(voidRow.sale_id) }} · {{ formatRupiah(voidRow.amount) }}</span>
                <span class="text-xs text-ink-muted">{{ formatTimestamp(voidRow.voided_at) }}</span>
              </div>
              <p class="mt-1 text-xs text-ink-muted">Alasan: {{ voidRow.reason }}</p>
              <p class="text-xs text-ink-muted">Oleh {{ voidRow.actor_name_snapshot }}<template v-if="voidRow.approver_name_snapshot"> · Disetujui {{ voidRow.approver_name_snapshot }}</template> · {{ approvalLabel(voidRow.approval_method) }}</p>
              <p class="text-xs text-ink-muted">Tunai yang dikembalikan: {{ formatRupiah(voidRow.cash_returned_amount ?? 0) }}</p>
            </li>
          </ul>
        </Card>

        <Card title="Semua transaksi sesi" :description="`${transactions.length} transaksi · Void tetap ditampilkan sebagai catatan audit`" flush>
          <div v-if="!transactions.length" class="p-5 text-sm text-ink-muted">Belum ada transaksi pada sesi ini.</div>
          <div v-else class="divide-y divide-border">
            <article v-for="sale in transactions" :key="sale.id" class="p-4 sm:p-5">
              <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                  <Link :href="route('sales.show', sale.id)" class="font-semibold text-brand hover:underline">{{ sale.number }}</Link>
                  <p class="mt-1 text-xs text-ink-muted">
                    {{ formatDateTime(sale.sold_at) }}
                    <span v-if="sale.customer_name"> · Pemesan: {{ sale.customer_name }}</span>
                    · {{ PAYMENT_LABELS[sale.payment_method] ?? sale.payment_method }}
                  </p>
                  <p v-if="sale.payment_method === 'mixed'" class="mt-1 text-xs font-medium text-ink-muted">{{ tenderDetails(sale) }}</p>
                  <p v-if="sale.voucher_code || sale.discount || sale.tax || sale.rounding_amount" class="mt-1 text-xs text-ink-muted">
                    <span v-if="sale.discount">Diskon {{ sale.discount_mode==='percentage'?`(${sale.discount_value}%)`:'' }} {{ formatRupiah(sale.discount) }}</span>
                    <span v-if="sale.voucher_code"> · Voucher {{ sale.voucher_code }} −{{ formatRupiah(sale.voucher_discount) }}</span>
                    <span v-if="sale.tax"> · {{ sale.tax_type?.toUpperCase() ?? 'Pajak' }} {{ formatRupiah(sale.tax) }}</span>
                    <span v-if="sale.rounding_amount"> · Pembulatan {{ formatRupiah(sale.rounding_amount) }}</span>
                  </p>
                </div>
                <div class="flex items-center gap-3">
                  <Badge :tone="sale.status === 'void' ? 'danger' : 'success'">{{ sale.status === 'void' ? 'Void' : 'Selesai' }}</Badge>
                  <span class="font-semibold tabular-nums text-ink">{{ formatRupiah(sale.total) }}</span>
                </div>
              </div>
              <ul class="mt-3 space-y-1.5 text-sm">
                <li v-for="item in sale.items" :key="item.id" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 text-ink-muted">
                  <span>{{ item.name_snapshot }} <span class="text-ink-subtle">× {{ formatNumber(item.qty) }}</span>
                    <Badge class="ml-1 align-middle" :tone="item.origin === 'manual' ? 'warning' : 'neutral'">{{ item.origin === 'manual' ? 'Input manual' : 'Produk katalog' }}</Badge>
                  </span>
                  <span class="tabular-nums">{{ formatRupiah(item.line_total) }}</span>
                </li>
              </ul>
              <div v-if="sale.void_audit" class="mt-3 rounded-xl border border-danger/20 bg-danger/5 p-3 text-xs leading-5">
                <p class="font-semibold text-ink">Audit Void · {{ formatTimestamp(sale.void_audit.voided_at) }}</p>
                <p class="mt-1 text-ink-muted">Alasan: {{ sale.void_audit.reason }}</p>
                <p class="text-ink-muted">Oleh: {{ sale.void_audit.actor_name_snapshot }} · Persetujuan: {{ approvalLabel(sale.void_audit.approval_method) }}<template v-if="sale.void_audit.approver_name_snapshot"> · Disetujui: {{ sale.void_audit.approver_name_snapshot }}</template></p>
                <p class="text-ink-muted">Tunai dikembalikan: {{ formatRupiah(sale.void_audit.cash_returned_amount ?? 0) }}</p>
              </div>
            </article>
          </div>
        </Card>

        <Card v-if="refunds.length" title="Riwayat refund terdahulu" description="Riwayat lama dipertahankan. Pembatalan baru dicatat sebagai Void.">
          <ul class="divide-y divide-border text-sm">
            <li v-for="refund in refunds" :key="refund.id" class="flex flex-wrap justify-between gap-2 py-3 first:pt-0 last:pb-0">
              <span class="text-ink">{{ refund.sale_number ?? 'Transaksi' }} · {{ formatRupiah(refund.amount) }} · {{ PAYMENT_LABELS[refund.method] ?? refund.method }}</span>
              <span class="text-xs text-ink-muted">{{ formatDateTime(refund.refunded_at) }} · {{ refund.actor_name_snapshot }}</span>
              <p class="basis-full text-xs text-ink-muted">{{ refund.reason }}</p>
            </li>
          </ul>
        </Card>
      </section>

      <section class="receipt-only" aria-label="Struk tutup sesi kasir">
        <div class="receipt-brand">POSIR - POS Kasir Pintar</div>
        <h1>RANGKUMAN TUTUP KASIR</h1>
        <p>Sesi: {{ session.id }}</p>
        <p>Kasir: {{ session.opened_by ?? '—' }}</p>
        <p>Buka: {{ formatDateTime(session.opened_at) }}</p>
        <p>Tutup: {{ session.closed_at ? formatDateTime(session.closed_at) : 'Masih terbuka' }}</p>
        <hr />
        <p>Jumlah transaksi <strong>{{ formatNumber(summary.orders_count) }}</strong></p>
        <p>Omzet sesi <strong>{{ formatRupiah(summary.revenue) }}</strong></p>
        <hr />
        <p v-for="(value, method) in summary.payment_methods" :key="method">
          {{ PAYMENT_LABELS[method] ?? method }} <strong>{{ formatRupiah(value) }}</strong>
        </p>
        <hr />
        <h2>TRANSAKSI</h2>
        <article v-for="sale in transactions" :key="sale.id" class="receipt-sale">
          <p><strong>{{ sale.number }}</strong><strong>{{ formatRupiah(sale.total) }}</strong></p>
          <p>{{ sale.customer_name ? `Pemesan: ${sale.customer_name}` : 'Tanpa nama pemesan' }} · {{ PAYMENT_LABELS[sale.payment_method] ?? sale.payment_method }} · {{ sale.status === 'void' ? 'VOID' : 'Selesai' }}</p>
          <p v-if="sale.payment_method === 'mixed'" class="receipt-tender">{{ tenderDetails(sale) }}</p>
          <p v-for="item in sale.items" :key="item.id" class="receipt-item">
            {{ item.origin === 'manual' ? 'Manual: ' : '' }}{{ item.name_snapshot }} ×{{ formatNumber(item.qty) }}
            <strong>{{ formatRupiah(item.line_total) }}</strong>
          </p>
          <p v-if="sale.void_audit" class="receipt-void">
            VOID {{ formatTimestamp(sale.void_audit.voided_at) }} · {{ sale.void_audit.reason }} · oleh {{ sale.void_audit.actor_name_snapshot }} · {{ approvalLabel(sale.void_audit.approval_method) }} · tunai kembali {{ formatRupiah(sale.void_audit.cash_returned_amount ?? 0) }}
          </p>
        </article>
        <hr />
        <p>Kas seharusnya <strong>{{ formatRupiah(summary.expected_cash) }}</strong></p>
        <p>Kas aktual <strong>{{ summary.counted_cash === null ? '—' : formatRupiah(summary.counted_cash) }}</strong></p>
        <p>Selisih <strong>{{ summary.difference === null ? '—' : formatRupiah(summary.difference) }}</strong></p>
        <p v-if="!is_final" class="receipt-warning">BELUM FINAL — MENUNGGU SINKRONISASI</p>
        <p class="receipt-footer">Dicetak {{ formatDateTime(Date.now()) }}</p>
      </section>
    </div>
  </AppLayout>
</template>

<style>
.receipt-only { display: none; }
@media print {
  @page { size: A4; margin: 12mm; }
  @page receipt { size: 80mm auto; margin: 3mm; }
  body[data-print-mode] * { visibility: hidden !important; }
  body[data-print-mode] #session-report,
  body[data-print-mode] #session-report * { visibility: visible !important; }
  body[data-print-mode='report'] .receipt-only { display: none !important; }
  body[data-print-mode='receipt'] .report-only { display: none !important; }
  body[data-print-mode='receipt'] .receipt-only { display: block !important; }
  body[data-print-mode='receipt'] #session-report { page: receipt; position: absolute; inset: 0 auto auto 0; width: 74mm; color: #111; font: 10pt/1.4 Arial, sans-serif; }
  body[data-print-mode='receipt'] .receipt-only h1 { margin: 8px 0; font-size: 12pt; text-align: center; }
  body[data-print-mode='receipt'] .receipt-only p { display: flex; justify-content: space-between; gap: 8px; margin: 4px 0; }
  body[data-print-mode='receipt'] .receipt-only h2 { margin: 8px 0; font-size: 10pt; }
  body[data-print-mode='receipt'] .receipt-sale { margin: 8px 0; border-bottom: 1px dashed #777; padding-bottom: 6px; }
  body[data-print-mode='receipt'] .receipt-sale .receipt-item { padding-left: 6px; font-size: 8pt; }
  body[data-print-mode='receipt'] .receipt-sale .receipt-tender { display: block; font-size: 8pt; overflow-wrap: anywhere; }
  body[data-print-mode='receipt'] .receipt-sale .receipt-void { display: block; font-size: 8pt; font-weight: 700; }
  body[data-print-mode='receipt'] .receipt-brand,
  body[data-print-mode='receipt'] .receipt-footer { text-align: center; }
  body[data-print-mode='receipt'] .receipt-warning { margin-top: 10px; font-weight: 700; text-align: center; }
  body[data-print-mode='report'] #session-report { color: #111; }
  body[data-print-mode='report'] #session-report > section { display: block; }
  body[data-print-mode='report'] #session-report article { break-inside: avoid; }
  body[data-print-mode='report'] a { color: #111; text-decoration: none; }
}
</style>
