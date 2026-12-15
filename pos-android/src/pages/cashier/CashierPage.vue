<script setup lang="ts">
import { onMounted, ref, computed } from 'vue'
import { Network } from '@capacitor/network'
import { storeToRefs } from 'pinia'
import AppHeader from '@/components/layout/AppHeader.vue'
import BottomSheet from '@/components/common/BottomSheet.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Badge } from '@/components/ui/badge'
import { CalendarClock, DoorOpen, DoorClosed, History, Printer, RefreshCw, AlertTriangle, CheckCircle2 } from 'lucide-vue-next'
import { useCashierStore } from '@/stores/cashier'
import { formatRupiah } from '@/lib/money'
import { formatDateTime, formatTime } from '@/lib/datetime'
import { useAccountStore } from '@/stores/account'
import { useSettingsStore } from '@/stores/settings'
import { usePrinterStore } from '@/stores/printer'
import { capabilities, type PrinterCapability } from '@/services/capabilities/registry'
import { buildSessionCloseReceipt, type SessionCloseReceiptInput } from '@/lib/receipt'
import type { CashierSession } from '@/db/types'
import type { SaleItem } from '@/db/types'
import type { DatedSale } from '@/repositories/sale.repo'
import { CashierSessionRepository } from '@/repositories/cashierSession.repo'
import { SaleRepository } from '@/repositories/sale.repo'
import { SaleItemRepository } from '@/repositories/saleItem.repo'
import { getDb } from '@/db/sqlite'
import { exportSalesPdf } from '@/lib/pdfReport'
import { validateSessionReport } from '@/lib/cashierSessionReport'

const cashier = useCashierStore()
const account = useAccountStore()
const settings = useSettingsStore()
const printerSettings = usePrinterStore()
const { current, recent, summary, isOpen, reportComplete, reportWarning, reportLoading } = storeToRefs(cashier)

// Form buka
const openingCashText = ref('')
const cashierName = ref('')
const openNote = ref('')
const opening = ref(false)
const showOwnerOpeningConfirmation = ref(false)
const showZeroOpeningConfirmation = ref(false)
const openError = ref('')

// Form tutup
const showClose = ref(false)
const countedCash = ref(0)
const closeNote = ref('')
const closing = ref(false)
const showClosedReport = ref(false)
const closedReport = ref<SessionCloseReceiptInput | null>(null)
const closeReceiptError = ref('')
const closeError = ref('')
const allowIncompleteClose = ref(false)
const printing = ref(false)
const showHistoryReport = ref(false)
const historyReportLoading = ref(false)
const historyReportError = ref('')
const historyReport = ref<SessionCloseReceiptInput | null>(null)
const historySales = ref<DatedSale[]>([])
const historyItems = ref<SaleItem[]>([])
const historyPostCloseCorrections = ref<Array<{ amount: number; cash_returned_amount: number; reason: string; voided_at: string; message: string }>>([])

const difference = computed(() =>
  summary.value ? countedCash.value - summary.value.expectedCash : 0,
)
const mixedTenderPresent = computed(() => summary.value?.allocationUnknown ?? false)
const needsIncompleteAcknowledgement = computed(() => !reportComplete.value || mixedTenderPresent.value)
const isOwnerOpening = computed(() => account.isAuthenticated && account.currentStore?.role === 'owner')
const openingCashValue = computed(() => {
  const raw = openingCashText.value.trim()
  if (!raw) return 0
  if (!/^\d+$/.test(raw)) return Number.NaN
  const amount = Number(raw)
  return Number.isSafeInteger(amount) ? amount : Number.NaN
})
const openingCashValid = computed(() => Number.isSafeInteger(openingCashValue.value) && openingCashValue.value >= 0)
const openingFormValid = computed(() => openingCashValid.value)

onMounted(async () => {
  await cashier.load()
  await cashier.loadRecent()
})

async function persistOpenSession(openedBy: string | null) {
  opening.value = true
  openError.value = ''
  try {
    await cashier.open(openingCashValue.value, openNote.value.trim() || undefined, openedBy)
    showOwnerOpeningConfirmation.value = false
    showZeroOpeningConfirmation.value = false
    openingCashText.value = ''
    cashierName.value = ''
    openNote.value = ''
  } catch (error) {
    openError.value = error instanceof Error ? error.message : 'Sesi kasir gagal dibuka.'
  } finally {
    opening.value = false
  }
}

async function confirmOwnerOpening() {
  const assignedCashier = cashierName.value.trim()
  if (!assignedCashier) {
    openError.value = 'Masukkan nama kasir yang sedang bertugas.'
    return
  }
  await persistOpenSession(assignedCashier)
}

async function confirmZeroOpening() {
  await persistOpenSession(account.user?.name ?? null)
}

function openSession() {
  if (!openingFormValid.value) {
    openError.value = 'Masukkan modal awal berupa angka rupiah bulat yang valid.'
    return
  }
  openError.value = ''
  if (isOwnerOpening.value) {
    showOwnerOpeningConfirmation.value = true
    return
  }
  if (openingCashValue.value === 0) {
    showZeroOpeningConfirmation.value = true
    return
  }
  return persistOpenSession(account.user?.name ?? null)
}

async function startClose() {
  const previousExpectedCash = summary.value?.expectedCash ?? 0
  countedCash.value = previousExpectedCash
  closeNote.value = ''
  allowIncompleteClose.value = false
  closeReceiptError.value = ''
  closeError.value = ''
  showClose.value = true
  try {
    await cashier.refreshSummary()
    if (countedCash.value === previousExpectedCash) countedCash.value = summary.value?.expectedCash ?? 0
  } catch (error) {
    closeError.value = error instanceof Error ? error.message : 'Ringkasan sesi gagal dimuat.'
  }
}

async function closeSession() {
  if (!current.value || !summary.value) return
  if (needsIncompleteAcknowledgement.value && !allowIncompleteClose.value) return
  closing.value = true
  try {
    const session: CashierSession = { ...current.value }
    const finalSummary = {
      ...summary.value,
      paymentBreakdown: [...summary.value.paymentBreakdown],
      productBreakdown: [...summary.value.productBreakdown],
    }
    const isReportComplete = reportComplete.value
    const reportCashComplete = isReportComplete && !mixedTenderPresent.value
    const closed = await cashier.close(countedCash.value, closeNote.value.trim() || undefined, finalSummary)
    const closedAt = closed.closed_at ?? Date.now()
    closedReport.value = {
      sessionId: session.id,
      openedAt: session.opened_at,
      closedAt,
      cashierName: session.opened_by ?? account.user?.name ?? null,
      summary: finalSummary,
      countedCash: countedCash.value,
      difference: countedCash.value - finalSummary.expectedCash,
      refundsComplete: isReportComplete,
      cashReconciliationComplete: reportCashComplete,
      pendingSync: closed.dirty === 1,
      storeName: settings.storeName,
      width: printerSettings.paperWidth,
      logo: settings.receiptLogo,
      header: settings.receiptHeader,
      footer: settings.receiptFooter,
    }
    showClose.value = false
    showClosedReport.value = true
  } catch (error) {
    closeError.value = error instanceof Error ? error.message : 'Sesi kasir gagal ditutup.'
  } finally {
    closing.value = false
  }
}

async function printClosedReport() {
  if (!closedReport.value || printing.value) return
  closeReceiptError.value = ''
  printing.value = true
  try {
    const printer = capabilities.get<PrinterCapability>('printer')
    if (!printer) throw new Error('Fitur printer belum tersedia di perangkat ini.')
    if (!(await printer.isAvailable())) throw new Error('Printer belum dipilih. Atur printer di Setelan → Printer.')
    await printer.print(buildSessionCloseReceipt(closedReport.value))
  } catch (error) {
    closeReceiptError.value = error instanceof Error ? error.message : 'Struk laporan gagal dicetak.'
  } finally {
    printing.value = false
  }
}

function paymentLabel(method: string): string {
  return ({ cash: 'Tunai', qris: 'QRIS', transfer: 'Transfer', edc: 'EDC', mixed: 'Campuran', split: 'Campuran' } as Record<string, string>)[method] ?? method
}

function modifierLabel(snapshot: string): string {
  try {
    return (JSON.parse(snapshot || '[]') as { option_name?: string }[])
      .map((modifier) => modifier.option_name)
      .filter((name): name is string => !!name)
      .join(', ')
  } catch {
    return ''
  }
}

function diffLabel(d: number | null): string {
  if (d == null) return '—'
  if (d === 0) return 'Pas'
  return d > 0 ? `Lebih ${formatRupiah(d)}` : `Kurang ${formatRupiah(-d)}`
}

async function openSessionReport(session: CashierSession) {
  if (session.status !== 'closed' || historyReportLoading.value) return
  historyReportLoading.value = true
  historyReportError.value = ''
  historyReport.value = null
  historySales.value = []
  historyItems.value = []
  historyPostCloseCorrections.value = []
  showHistoryReport.value = true
  try {
    const repository = new CashierSessionRepository(getDb())
    const [sessionSales, items] = await Promise.all([
      new SaleRepository(getDb()).listForSession(session.id),
      new SaleItemRepository(getDb()).listForSession(session.id),
    ])
    let refunds: { amount: number; method: string }[] = []
    let reportVerified = false
    let postCloseCorrections: Array<{ sale_id: string; amount: number; cash_returned_amount: number; reason: string; voided_at: string; message: string }> = []
    if (session.dirty === 0 && account.isAuthenticated && account.currentStoreId && (await Network.getStatus()).connected) {
      try {
        const report = await account.api.cashierSessionReport(session.id)
        validateSessionReport(report, session, sessionSales)
        const verifiedRefunds = report.refunds.map(({ amount, method }) => ({ amount, method }))
        const summary = await repository.summary(session, verifiedRefunds)
        if (report.void_count !== report.voids.length
          || report.void_total !== report.voids.reduce((total, row) => total + row.amount, 0)
          || report.cash_returned_total !== report.voids.reduce((total, row) => total + row.cash_returned_amount, 0)
          || (session.status === 'closed' && report.summary.expected_cash !== summary.expectedCash)
          || report.summary.orders_count !== summary.salesCount
          || report.summary.revenue !== summary.salesTotal) throw new Error('Ringkasan sesi atau audit Void belum cocok dengan server.')
        postCloseCorrections = report.post_close_void_corrections
        refunds = verifiedRefunds
        reportVerified = true
      } catch (error) {
        historyReportError.value = error instanceof Error ? error.message : 'Verifikasi laporan server gagal.'
      }
    }
    const summary = await repository.summary(session, refunds)
    historySales.value = sessionSales
    historyItems.value = items
    historyPostCloseCorrections.value = postCloseCorrections
    const closedAt = session.closed_at ?? Date.now()
    historyReport.value = {
      sessionId: session.id,
      openedAt: session.opened_at,
      closedAt,
      cashierName: session.opened_by ?? null,
      summary,
      countedCash: session.counted_cash ?? 0,
      difference: session.difference ?? 0,
      refundsComplete: reportVerified,
      cashReconciliationComplete: reportVerified && !summary.allocationUnknown,
      pendingSync: session.dirty === 1 || sessionSales.some((row) => row.dirty === 1) || items.some((row) => row.dirty === 1),
      storeName: settings.storeName,
      width: printerSettings.paperWidth,
      logo: settings.receiptLogo,
      header: settings.receiptHeader,
      footer: settings.receiptFooter,
    }
    showHistoryReport.value = true
  } catch (error) {
    historyReportError.value = error instanceof Error ? error.message : 'Laporan sesi gagal dimuat.'
  } finally {
    historyReportLoading.value = false
  }
}

async function printHistoryReport() {
  const report = historyReport.value
  if (!report || printing.value) return
  printing.value = true
  historyReportError.value = ''
  try {
    const printer = capabilities.get<PrinterCapability>('printer')
    if (!printer) throw new Error('Fitur printer belum tersedia di perangkat ini.')
    if (!(await printer.isAvailable())) throw new Error('Printer belum dipilih. Atur printer di Setelan → Printer.')
    await printer.print(buildSessionCloseReceipt(report))
  } catch (error) {
    historyReportError.value = error instanceof Error ? error.message : 'Struk sesi gagal dicetak.'
  } finally {
    printing.value = false
  }
}

async function exportHistoryPdf() {
  const report = historyReport.value
  if (!report) return
  historyReportError.value = ''
  try {
    const payments = report.summary.paymentBreakdown.map((row) => `${paymentLabel(row.method)}: ${row.orders} transaksi · ${formatRupiah(row.total)}`)
    await exportSalesPdf({
      filename: `laporan-sesi-kasir-${report.sessionId.slice(0, 8)}.pdf`,
      range: { from: report.openedAt, to: report.closedAt, preset: 'custom' },
      sales: historySales.value,
      items: historyItems.value,
      storeName: report.storeName,
      title: 'Laporan Sesi Kasir',
      sessionDetails: [
        `ID sesi: ${report.sessionId}`,
        `Kasir: ${report.cashierName || 'Tidak dicatat'} · Dibuka: ${formatDateTime(report.openedAt)} · Ditutup: ${formatDateTime(report.closedAt)}`,
        `Modal awal: ${formatRupiah(report.summary.openingCash)} · Kas seharusnya: ${formatRupiah(report.summary.expectedCash)} · Uang dihitung: ${formatRupiah(report.countedCash)} · Selisih: ${formatRupiah(report.difference)}`,
        `Status: ${report.pendingSync || !report.refundsComplete || report.cashReconciliationComplete === false ? 'BELUM FINAL — sinkronisasi atau verifikasi data belum lengkap' : 'Final menurut data perangkat dan verifikasi server yang tersedia'}`,
        `Void: ${report.summary.voidCount} transaksi · ${formatRupiah(report.summary.voidTotal)} · kas kembali ${formatRupiah(report.summary.cashReturnedTotal)}`,
        ...(report.refundsComplete && report.summary.legacyRefundCount > 0
          ? [`Refund historis: ${report.summary.legacyRefundCount} transaksi · ${formatRupiah(report.summary.refundTotal)}`]
          : []),
        ...historyPostCloseCorrections.value.map((correction) => `Koreksi Void setelah tutup: ${formatRupiah(correction.cash_returned_amount)} · ${correction.reason} · ${correction.message}`),
        ...payments.map((line) => `Metode pembayaran — ${line}`),
      ],
    })
  } catch (error) {
    historyReportError.value = error instanceof Error ? error.message : 'PDF sesi gagal dibuat.'
  }
}
</script>

<template>
  <div>
    <AppHeader title="Buka/Tutup Kasir" back />

    <div class="space-y-5 p-4">
      <!-- Sesi aktif -->
      <template v-if="isOpen && current && summary">
        <Card class="border-success/30 bg-success/5">
          <CardContent class="space-y-4 p-4">
            <div class="flex items-center gap-3">
              <div class="flex size-11 items-center justify-center rounded-xl bg-success/15 text-success">
                <DoorOpen class="size-5" />
              </div>
              <div class="flex-1">
                <p class="text-sm font-semibold">Kasir Terbuka</p>
                <p class="text-xs text-muted-foreground">
                  Dibuka {{ formatDateTime(current.opened_at) }}
                </p>
              </div>
              <Badge class="bg-success">Aktif</Badge>
            </div>

            <div class="grid grid-cols-2 gap-3">
              <div class="rounded-xl bg-background p-3">
                <p class="text-xs text-muted-foreground">Modal awal</p>
                <p class="mt-0.5 text-sm font-bold">{{ formatRupiah(summary.openingCash) }}</p>
              </div>
              <div class="rounded-xl bg-background p-3">
                <p class="text-xs text-muted-foreground">Penjualan tunai</p>
                <p class="mt-0.5 text-sm font-bold">{{ formatRupiah(summary.cashSales) }}</p>
              </div>
              <div class="rounded-xl bg-background p-3">
                <p class="text-xs text-muted-foreground">Transaksi</p>
                <p class="mt-0.5 text-sm font-bold">
                  {{ summary.salesCount }}
                  <span class="text-xs font-normal text-muted-foreground">
                    · {{ formatRupiah(summary.salesTotal) }}
                  </span>
                </p>
              </div>
              <div class="rounded-xl bg-success/10 p-3">
                <p class="text-xs text-success">Perkiraan di laci</p>
                <p class="mt-0.5 text-sm font-bold text-success">
                  {{ formatRupiah(summary.expectedCash) }}
                </p>
              </div>
            </div>

            <Button class="w-full gap-2" variant="destructive" :disabled="reportLoading" @click="startClose">
              <DoorClosed class="size-4" /> Tutup Kasir
            </Button>
          </CardContent>
        </Card>
      </template>

      <!-- Buka kasir -->
      <template v-else>
        <Card>
          <CardContent class="space-y-4 p-4">
            <div class="flex items-center gap-3">
              <div class="flex size-11 items-center justify-center rounded-xl bg-primary/10 text-primary">
                <DoorOpen class="size-5" />
              </div>
              <div class="flex-1">
                <p class="text-sm font-semibold">Buka Kasir</p>
                <p class="text-xs text-muted-foreground">
                  Mulai sesi dengan mencatat modal awal di laci.
                </p>
              </div>
            </div>

            <div class="space-y-1.5">
              <Label for="opening-cash">Modal awal (uang di laci)</Label>
              <div class="relative">
                <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">Rp</span>
                <input id="opening-cash" v-model="openingCashText" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" aria-describedby="opening-cash-help" :aria-invalid="!openingCashValid" placeholder="0" class="flex h-11 w-full rounded-md border border-input bg-background py-2 pl-9 pr-3 text-base font-semibold text-foreground placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-1" />
              </div>
              <p id="opening-cash-help" class="text-xs text-muted-foreground">Isi nominal rupiah bulat yang tersedia di laci. Kosong dihitung Rp0 dan akan meminta konfirmasi.</p>
              <p v-if="!openingCashValid" role="alert" class="text-xs text-destructive">Masukkan nominal rupiah bulat yang valid.</p>
            </div>
            <div v-if="isOwnerOpening" class="rounded-xl bg-muted/50 p-3">
              <p class="text-xs text-muted-foreground">Identitas kasir</p>
              <p class="mt-0.5 text-sm">Setelah menekan <span class="font-semibold">Buka Kasir</span>, isi nama kasir yang sedang bertugas.</p>
            </div>
            <div v-else-if="account.isAuthenticated" class="rounded-xl bg-muted/50 p-3">
              <p class="text-xs text-muted-foreground">Kasir yang bertugas</p>
              <p class="mt-0.5 text-sm font-semibold">{{ account.user?.name || 'Nama akun tidak tersedia' }}</p>
              <p class="mt-1 text-xs text-muted-foreground">Nama diambil dari akun yang sedang login.</p>
            </div>
            <div class="space-y-1.5">
              <Label for="open-note">Catatan (opsional)</Label>
              <Input id="open-note" v-model="openNote" placeholder="mis. shift pagi" />
            </div>

            <p v-if="openError" role="alert" class="rounded-xl bg-destructive/10 p-3 text-sm text-destructive">{{ openError }}</p>

            <Button class="w-full gap-2" :disabled="opening || !openingFormValid" @click="openSession">
              <DoorOpen class="size-4" />
              {{ opening ? 'Membuka…' : 'Buka Kasir' }}
            </Button>
          </CardContent>
        </Card>
      </template>

      <!-- Riwayat sesi -->
      <section class="space-y-2">
        <p class="flex items-center gap-1.5 px-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
          <History class="size-3.5" /> Riwayat Sesi
        </p>

        <div v-if="recent.length" class="overflow-hidden rounded-2xl border border-border bg-card divide-y divide-border">
          <div
            v-for="s in recent"
            :key="s.id"
            class="flex items-center gap-3 p-3.5"
            :class="s.status === 'closed' ? 'cursor-pointer active:bg-accent/60' : ''"
            :role="s.status === 'closed' ? 'button' : undefined"
            :tabindex="s.status === 'closed' ? 0 : undefined"
            @click="openSessionReport(s)"
            @keydown.enter="openSessionReport(s)"
            @keydown.space.prevent="openSessionReport(s)"
          >
            <div
              class="flex size-10 shrink-0 items-center justify-center rounded-xl"
              :class="s.status === 'open' ? 'bg-success/10 text-success' : 'bg-muted text-muted-foreground'"
            >
              <component :is="s.status === 'open' ? DoorOpen : DoorClosed" class="size-5" />
            </div>
            <div class="min-w-0 flex-1">
              <p class="truncate text-sm font-medium">
                {{ formatDateTime(s.opened_at) }}
              </p>
              <p class="mt-0.5 text-xs text-muted-foreground">
                <template v-if="s.closed_at">Tutup {{ formatTime(s.closed_at) }} · </template>
                Modal {{ formatRupiah(s.opening_cash) }}
              </p>
            </div>
            <div class="text-right">
              <Badge v-if="s.status === 'open'" class="bg-success">Aktif</Badge>
              <template v-else>
                <p class="text-sm font-semibold">{{ formatRupiah(s.counted_cash ?? 0) }}</p>
                <p
                  class="text-xs font-medium"
                  :class="(s.difference ?? 0) === 0 ? 'text-muted-foreground' : (s.difference ?? 0) > 0 ? 'text-success' : 'text-destructive'"
                >
                  {{ diffLabel(s.difference) }}
                </p>
              </template>
            </div>
            <span v-if="s.status === 'closed'" class="sr-only">Buka laporan sesi</span>
          </div>
        </div>

        <EmptyState
          v-else
          :icon="CalendarClock"
          title="Belum ada sesi"
          description="Buka kasir untuk mulai mencatat sesi penjualan."
        />
      </section>
    </div>

    <!-- Sheet tutup kasir -->
    <BottomSheet :open="showClose" title="Pratinjau tutup kasir" wide @update:open="showClose = $event">
      <div v-if="summary" class="space-y-4 p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-border bg-card p-4">
          <div>
            <p class="text-sm font-semibold">Ringkasan sejak kasir dibuka</p>
            <p class="mt-1 text-xs text-muted-foreground">
              {{ current ? formatDateTime(current.opened_at) : '' }} sampai sekarang · {{ summary.salesCount }} pesanan
            </p>
            <p v-if="reportComplete" class="mt-1 text-xs text-success">Pratinjau tersinkron ke server · sesi masih terbuka, snapshot final dibuat saat sesi ditutup.</p>
            <p v-else class="mt-1 text-xs text-muted-foreground">Pratinjau lokal · menunggu verifikasi server.</p>
          </div>
          <Button size="sm" variant="outline" class="gap-2" :disabled="reportLoading" @click="cashier.refreshSummary">
            <RefreshCw class="size-4" :class="reportLoading ? 'animate-spin' : ''" />
            {{ reportLoading ? 'Memuat…' : 'Muat ulang' }}
          </Button>
        </div>

        <div v-if="!reportComplete" class="flex gap-3 rounded-2xl border border-warning/40 bg-warning/10 p-4 text-sm">
          <AlertTriangle class="mt-0.5 size-5 shrink-0 text-warning" />
          <div>
            <p class="font-semibold">Laporan sesi belum terverifikasi</p>
            <p class="mt-1 text-xs text-muted-foreground">
              {{ reportWarning || 'Sambungkan perangkat dan sinkronkan sesi untuk memverifikasi transaksi, Void, dan refund historis.' }}
              Sesi tetap bisa ditutup offline, tetapi laporan ditandai sementara sampai diverifikasi server.
            </p>
          </div>
        </div>

        <div v-if="mixedTenderPresent" class="flex gap-3 rounded-2xl border border-warning/40 bg-warning/10 p-4 text-sm">
          <AlertTriangle class="mt-0.5 size-5 shrink-0 text-warning" />
          <div>
            <p class="font-semibold">Ada pembayaran tanpa alokasi valid</p>
            <p class="mt-1 text-xs text-muted-foreground">Nominal transaksi tetap dicatat, tetapi bagian tunai belum dapat dipastikan. Perkiraan isi laci bersifat sementara; periksa transaksi lama sebelum menutup sesi.</p>
          </div>
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
          <section class="space-y-3 rounded-2xl border border-border bg-card p-4">
            <div class="flex items-center justify-between">
              <h3 class="text-sm font-semibold">Pemasukan per metode</h3>
              <span class="text-xs text-muted-foreground">{{ summary.salesCount }} pesanan</span>
            </div>
            <div v-if="summary.paymentBreakdown.length" class="space-y-2">
              <div v-for="payment in summary.paymentBreakdown" :key="payment.method" class="flex items-center justify-between gap-3 text-sm">
                <span class="text-muted-foreground">{{ paymentLabel(payment.method) }} <span class="text-xs">({{ payment.orders }}x)</span></span>
                <span class="font-semibold tabular-nums">{{ formatRupiah(payment.total) }}</span>
              </div>
            </div>
            <p v-else class="text-sm text-muted-foreground">Belum ada penjualan pada sesi ini.</p>
            <div class="border-t border-border pt-3">
              <div class="flex justify-between text-sm"><span class="text-muted-foreground">Omzet transaksi selesai</span><span>{{ formatRupiah(summary.salesTotal) }}</span></div>
              <div class="mt-1 flex justify-between text-sm"><span class="text-muted-foreground">Void ({{ summary.voidCount }})</span><span>{{ formatRupiah(summary.voidTotal) }}</span></div>
              <div v-if="summary.legacyRefundCount" class="mt-1 flex justify-between text-sm"><span class="text-muted-foreground">Refund historis ({{ summary.legacyRefundCount }})</span><span>−{{ formatRupiah(summary.refundTotal) }}</span></div>
              <div class="mt-2 flex justify-between border-t border-border pt-2 font-semibold"><span>Penjualan bersih</span><span>{{ reportComplete ? formatRupiah(summary.netSales) : 'Belum final' }}</span></div>
            </div>
            <p v-if="summary.allocationUnknown" class="text-xs text-muted-foreground">
              Rincian metode untuk sebagian transaksi lama tidak tersedia; jangan menebak nominal tunai.
            </p>
          </section>

          <section class="space-y-3 rounded-2xl border border-border bg-card p-4">
            <div class="flex items-center justify-between">
              <h3 class="text-sm font-semibold">Rangkuman produk terjual</h3>
              <span class="text-xs text-muted-foreground">{{ summary.productBreakdown.length }} jenis</span>
            </div>
            <div v-if="summary.productBreakdown.length" class="max-h-56 space-y-2 overflow-y-auto pr-1">
              <div v-for="(product, index) in summary.productBreakdown" :key="`${product.name}-${product.modifiersSnapshot}-${index}`" class="flex items-start justify-between gap-3 text-sm">
                <div class="min-w-0">
                  <p class="font-medium">{{ product.quantity }}× {{ product.name }}</p>
                  <p v-if="product.origin === 'manual'" class="text-xs font-semibold text-warning-foreground">Input manual</p>
                  <p v-if="modifierLabel(product.modifiersSnapshot)" class="truncate text-xs text-muted-foreground">{{ modifierLabel(product.modifiersSnapshot) }}</p>
                </div>
                <span class="shrink-0 font-medium tabular-nums">{{ formatRupiah(product.total) }}</span>
              </div>
            </div>
            <p v-else class="text-sm text-muted-foreground">Belum ada produk terjual pada sesi ini.</p>
          </section>

          <section class="space-y-2 rounded-2xl bg-muted/50 p-4 text-sm lg:col-span-2">
            <h3 class="mb-3 font-semibold">Rekonsiliasi uang di laci</h3>
            <p class="mb-3 text-xs text-muted-foreground">Hitung uang tunai fisik. QRIS, transfer, dan EDC tercatat sebagai pemasukan, tetapi tidak menambah isi laci.</p>
            <div class="flex justify-between"><span class="text-muted-foreground">Modal awal</span><span>{{ formatRupiah(summary.openingCash) }}</span></div>
            <div class="flex justify-between"><span class="text-muted-foreground">+ Penjualan tunai</span><span>{{ formatRupiah(summary.cashSales) }}</span></div>
            <div v-if="summary.manualIn" class="flex justify-between"><span class="text-muted-foreground">+ Kas masuk manual</span><span>{{ formatRupiah(summary.manualIn) }}</span></div>
            <div v-if="summary.manualOut" class="flex justify-between"><span class="text-muted-foreground">− Kas keluar manual</span><span>{{ formatRupiah(summary.manualOut) }}</span></div>
            <div v-if="summary.cashRefunds" class="flex justify-between"><span class="text-muted-foreground">− Refund tunai</span><span>{{ formatRupiah(summary.cashRefunds) }}</span></div>
            <div v-if="summary.cashVoidReturns" class="flex justify-between"><span class="text-muted-foreground">− Pengembalian tunai Void sebelum tutup</span><span>{{ formatRupiah(summary.cashVoidReturns) }}</span></div>
            <div v-if="summary.cashReturnedTotal > summary.cashVoidReturns" class="flex justify-between text-warning-foreground"><span>Kas dikembalikan via Void setelah tutup</span><span>{{ formatRupiah(summary.cashReturnedTotal - summary.cashVoidReturns) }}</span></div>
            <div class="flex justify-between border-t border-border pt-2 font-semibold"><span>Kas seharusnya di laci</span><span>{{ formatRupiah(summary.expectedCash) }}</span></div>
          </section>
        </div>

        <p class="text-xs text-muted-foreground">Laporan ini hanya mencakup transaksi selesai sejak sesi dibuka. Open Bill yang belum dibayar tidak dihitung.</p>

        <div class="grid gap-4 sm:grid-cols-2">
          <div class="space-y-1.5">
            <Label for="counted-cash">Uang aktual yang dihitung</Label>
            <MoneyInput id="counted-cash" v-model="countedCash" class="h-12 text-lg font-semibold" />
          </div>
          <div class="flex items-end justify-between rounded-xl bg-muted/50 px-4 py-3">
            <span class="text-sm text-muted-foreground">Selisih kas</span>
            <span class="text-lg font-bold" :class="difference === 0 || difference > 0 ? 'text-success' : 'text-destructive'">
              {{ difference === 0 ? 'Pas' : (difference > 0 ? '+' : '') + formatRupiah(difference) }}
            </span>
          </div>
        </div>

        <label v-if="needsIncompleteAcknowledgement" class="flex cursor-pointer items-start gap-3 rounded-xl border border-border p-3 text-xs">
          <input v-model="allowIncompleteClose" type="checkbox" class="mt-0.5 size-4 accent-primary" />
          <span>Saya memahami laporan belum terverifikasi atau alokasi pembayaran belum lengkap. Saya tetap ingin menutup sesi memakai data perangkat.</span>
        </label>

        <div class="space-y-1.5">
          <Label for="close-note">Catatan tutup sesi (opsional)</Label>
          <Input id="close-note" v-model="closeNote" placeholder="mis. selisih karena kembalian" />
        </div>

        <p v-if="closeError" class="rounded-xl bg-destructive/10 p-3 text-sm text-destructive">{{ closeError }}</p>

        <div class="sticky bottom-0 -mx-4 flex gap-3 border-t border-border bg-background/95 p-4 pb-[calc(1rem+env(safe-area-inset-bottom))] backdrop-blur sm:-mx-6 sm:px-6">
          <Button class="h-12 flex-1 gap-2 text-base" variant="destructive" :disabled="closing || reportLoading || (needsIncompleteAcknowledgement && !allowIncompleteClose)" @click="closeSession">
            <DoorClosed class="size-4" /> {{ closing ? 'Menutup…' : 'Tutup Sesi' }}
          </Button>
        </div>
      </div>
    </BottomSheet>

    <BottomSheet :open="showClosedReport" title="Sesi kasir ditutup" @update:open="showClosedReport = $event">
      <div class="space-y-4 p-5">
        <div class="rounded-2xl border border-success/30 bg-success/5 p-4">
          <div class="flex items-center gap-3">
            <CheckCircle2 class="size-6 text-success" />
            <div>
              <p class="font-semibold">Penutupan tersimpan</p>
              <p class="text-xs text-muted-foreground">{{ closedReport ? formatDateTime(closedReport.closedAt) : '' }} · Struk bisa dicetak sekarang.</p>
            </div>
          </div>
          <div v-if="closedReport" class="mt-4 space-y-1 border-t border-border/60 pt-3 text-sm">
            <div class="flex justify-between"><span class="text-muted-foreground">Total penjualan</span><span>{{ formatRupiah(closedReport.summary.salesTotal) }}</span></div>
            <div class="flex justify-between"><span class="text-muted-foreground">Kas diharapkan</span><span>{{ formatRupiah(closedReport.summary.expectedCash) }}</span></div>
            <div class="flex justify-between font-semibold"><span>Selisih kas</span><span>{{ formatRupiah(closedReport.difference) }}</span></div>
          </div>
        </div>
        <p v-if="closedReport?.pendingSync" class="flex gap-2 rounded-xl bg-warning/10 p-3 text-xs text-muted-foreground">
          <AlertTriangle class="size-4 shrink-0 text-warning" /> Penutupan tersimpan di perangkat dan menunggu sinkronisasi.
        </p>
        <p v-if="closeReceiptError" class="rounded-xl bg-destructive/10 p-3 text-sm text-destructive">{{ closeReceiptError }} Sesi sudah tertutup; cetak dapat dicoba lagi dari layar ini.</p>
        <div class="flex gap-3">
          <Button class="h-12 flex-1 gap-2" :disabled="printing" @click="printClosedReport">
            <Printer class="size-4" /> {{ printing ? 'Mencetak…' : 'Cetak ringkasan' }}
          </Button>
          <Button class="h-12" variant="outline" @click="showClosedReport = false">Selesai</Button>
        </div>
        <p v-if="closedReport && (!closedReport.refundsComplete || closedReport.cashReconciliationComplete === false)" class="rounded-xl bg-warning/10 p-3 text-xs text-muted-foreground">
          Laporan ditutup dengan angka sementara karena belum terverifikasi server atau alokasi metode pembayaran belum lengkap.
        </p>
      </div>
    </BottomSheet>

    <BottomSheet :open="showHistoryReport" title="Laporan sesi kasir" wide @update:open="showHistoryReport = $event">
      <div v-if="historyReport" class="space-y-4 p-4 sm:p-6">
        <div class="rounded-2xl border border-border bg-card p-4 text-sm">
          <p class="font-semibold">{{ settings.storeName }}</p>
          <p class="mt-1 text-muted-foreground">{{ historyReport.cashierName || 'Kasir' }} · {{ formatDateTime(historyReport.openedAt) }} sampai {{ formatDateTime(historyReport.closedAt) }}</p>
          <div class="mt-3 grid grid-cols-2 gap-2">
            <p>Transaksi: <strong>{{ historyReport.summary.salesCount }}</strong></p>
            <p>Omzet selesai: <strong>{{ formatRupiah(historyReport.summary.salesTotal) }}</strong></p>
            <p>Void: <strong>{{ historyReport.summary.voidCount }} · {{ formatRupiah(historyReport.summary.voidTotal) }}</strong></p>
            <p v-if="historyReport.refundsComplete && historyReport.summary.legacyRefundCount > 0">Refund historis: <strong>{{ historyReport.summary.legacyRefundCount }} · {{ formatRupiah(historyReport.summary.refundTotal) }}</strong></p>
            <p>Kas kembali via Void: <strong>{{ formatRupiah(historyReport.summary.cashReturnedTotal) }}</strong></p>
            <p>Kas seharusnya: <strong>{{ formatRupiah(historyReport.summary.expectedCash) }}</strong></p>
            <p>Kas dihitung: <strong>{{ formatRupiah(historyReport.countedCash) }}</strong></p>
          </div>
          <div v-if="historyPostCloseCorrections.length" class="mt-3 space-y-2 border-t border-border pt-3">
            <p class="font-semibold text-warning-foreground">Koreksi Void setelah sesi ditutup</p>
            <div v-for="correction in historyPostCloseCorrections" :key="`${correction.voided_at}-${correction.amount}`" class="rounded-lg bg-warning/10 p-2 text-xs">
              <p>{{ formatDateTime(Date.parse(correction.voided_at)) }} · {{ correction.reason }}</p>
              <p class="mt-1">Kas kembali {{ formatRupiah(correction.cash_returned_amount) }}. {{ correction.message }}</p>
            </div>
          </div>
        </div>
        <p v-if="historyReport.pendingSync || !historyReport.refundsComplete || historyReport.cashReconciliationComplete === false" class="rounded-xl bg-warning/10 p-3 text-sm text-warning-foreground">Laporan belum final. Ada data yang belum tersinkron atau belum terverifikasi server.</p>
        <p v-if="historyReportError" role="alert" class="rounded-xl bg-destructive/10 p-3 text-sm text-destructive">{{ historyReportError }}</p>
        <div class="grid grid-cols-2 gap-2">
          <Button variant="outline" class="min-h-12 gap-2" :disabled="printing" @click="printHistoryReport"><Printer class="size-4" /> Cetak struk tutup</Button>
          <Button class="min-h-12 gap-2" @click="exportHistoryPdf">Export PDF lengkap</Button>
        </div>
      </div>
      <div v-else class="p-5 text-sm text-muted-foreground">{{ historyReportLoading ? 'Memuat laporan…' : historyReportError || 'Pilih sesi yang sudah selesai.' }}</div>
    </BottomSheet>

    <BottomSheet :open="showOwnerOpeningConfirmation" title="Konfirmasi buka kasir" @update:open="showOwnerOpeningConfirmation = $event">
      <div class="space-y-4 p-5">
        <div class="rounded-xl border border-border bg-muted/50 p-4">
          <p class="text-sm text-muted-foreground">Modal awal di laci</p>
          <p class="mt-1 text-xl font-bold">{{ formatRupiah(openingCashValue) }}</p>
          <p v-if="openingCashValue === 0" class="mt-2 text-sm text-warning">Modal awal Rp0. Pastikan benar tidak ada uang modal di laci.</p>
        </div>
        <div class="space-y-1.5">
          <Label for="cashier-on-duty">Nama kasir yang sedang bertugas <span class="text-destructive">*</span></Label>
          <Input id="cashier-on-duty" v-model="cashierName" autocomplete="name" required placeholder="Masukkan nama kasir" class="h-11 text-base" />
          <p class="text-xs text-muted-foreground">Nama ini dicatat di sesi dan laporan kasir.</p>
          <p v-if="!cashierName.trim()" role="alert" class="text-xs text-destructive">Nama kasir wajib diisi.</p>
        </div>
        <p v-if="openError" role="alert" class="rounded-xl bg-destructive/10 p-3 text-sm text-destructive">{{ openError }}</p>
        <div class="flex gap-3">
          <Button class="min-h-12 flex-1" variant="outline" :disabled="opening" @click="showOwnerOpeningConfirmation = false">Batal</Button>
          <Button class="min-h-12 flex-1" :disabled="opening || !cashierName.trim()" @click="confirmOwnerOpening">{{ opening ? 'Membuka…' : openingCashValue === 0 ? 'Ya, buka dengan Rp0' : 'Konfirmasi & buka kasir' }}</Button>
        </div>
      </div>
    </BottomSheet>

    <BottomSheet :open="showZeroOpeningConfirmation" title="Konfirmasi modal awal Rp0" @update:open="showZeroOpeningConfirmation = $event">
      <div class="space-y-4 p-5">
        <div id="zero-opening-confirmation" class="rounded-xl border border-warning/40 bg-warning/10 p-4" role="status" aria-labelledby="zero-opening-title" aria-describedby="zero-opening-description">
          <p id="zero-opening-title" class="font-semibold">Modal awal tercatat Rp0</p>
          <p id="zero-opening-description" class="mt-1 text-sm text-muted-foreground">Pastikan laci kas memang tidak memiliki uang modal sebelum membuka sesi.</p>
        </div>
        <div class="flex gap-3">
          <Button class="min-h-12 flex-1" variant="outline" :disabled="opening" @click="showZeroOpeningConfirmation = false">Periksa kembali</Button>
          <Button class="min-h-12 flex-1" :disabled="opening || !openingFormValid" @click="confirmZeroOpening">{{ opening ? 'Membuka…' : 'Ya, buka dengan Rp0' }}</Button>
        </div>
      </div>
    </BottomSheet>
  </div>
</template>
