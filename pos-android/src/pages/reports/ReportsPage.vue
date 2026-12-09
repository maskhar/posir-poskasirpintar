<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { storeToRefs } from 'pinia'
import VueApexCharts from 'vue3-apexcharts'
import type { ApexOptions } from 'apexcharts'
import AppHeader from '@/components/layout/AppHeader.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import ExportDialog from '@/components/common/ExportDialog.vue'
import {
  BarChart3, Download, ShoppingCart, ArrowDownLeft, ArrowUpRight, Cloud, CloudOff, Info,
} from 'lucide-vue-next'
import MonthlyPeriodFilter from '@/components/reports/MonthlyPeriodFilter.vue'
import { useReportsStore, type ReportSource } from '@/stores/reports'
import { useSalesStore } from '@/stores/sales'
import { useCashflowStore } from '@/stores/cashflow'
import { formatRupiah } from '@/lib/money'
import { formatDate, formatDateTime, nowMs } from '@/lib/datetime'
import { rangeLabel } from '@/lib/dateRange'
import { exportMonthlyReportPdf } from '@/lib/pdfReport'
import { useAccountStore } from '@/stores/account'
import { settledTenderAmounts } from '@/services/paymentAllocations'
import type { MonthlyReportResponse } from '@/services/api/client'

const reports = useReportsStore()
const account = useAccountStore()
const sales = useSalesStore()
const cashflow = useCashflowStore()
const { source, range, loading, todaySalesSummary, todayCashflow, chart, hasChartData, cloudReport, reportError, localPending, reportSummary, reportDaily, reportCashflow } =
  storeToRefs(reports)

const todayLabel = computed(() => formatDate(nowMs()))
const trendLabel = computed(() => rangeLabel(range.value))
const reportGeneratedAt = computed(() => {
  const value = cloudReport.value?.generated_at
  const time = value ? Date.parse(value) : NaN
  return Number.isFinite(time) ? formatDateTime(time) : null
})
const reportDayFormatter = new Intl.DateTimeFormat('id-ID', { day: '2-digit', month: 'short', year: 'numeric' })

const deviceMonthlyReport = computed<MonthlyReportResponse>(() => {
  const byTender = new Map<string, { method: string; count: number; total: number }>()
  for (const sale of reports.rangeSales) {
    if (sale.status !== 'completed') continue
    const allocations = settledTenderAmounts(sale)
    for (const allocation of allocations ?? []) {
      const row = byTender.get(allocation.method) ?? { method: allocation.method, count: 0, total: 0 }
      row.count++
      row.total += allocation.amount
      byTender.set(allocation.method, row)
    }
  }
  const cashByDay = new Map<string, { income: number; expense: number }>()
  for (const entry of reports.rangeCash) {
    const key = new Date(entry.occurred_at)
    if (!Number.isFinite(key.getTime())) continue
    const date = `${key.getFullYear()}-${String(key.getMonth() + 1).padStart(2, '0')}-${String(key.getDate()).padStart(2, '0')}`
    const row = cashByDay.get(date) ?? { income: 0, expense: 0 }
    if (entry.direction === 'debit') row.income += entry.amount
    else row.expense += entry.amount
    cashByDay.set(date, row)
  }
  const cashDaily = reportDaily.value.map((row) => {
    const cash = cashByDay.get(row.date) ?? { income: 0, expense: 0 }
    return { date: row.date, ...cash, net: cash.income - cash.expense }
  })
  return {
    period: {
      from: formatReportDayKey(range.value.from),
      to: formatReportDayKey(range.value.to),
      timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
    },
    summary: { ...reportSummary.value },
    daily: reportDaily.value,
    payment_mix: [...byTender.values()],
    cashflow: { ...reportCashflow.value, daily: cashDaily },
    generated_at: new Date().toISOString(),
  }
})

function formatReportDayKey(value: number): string {
  const date = new Date(value)
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
}

function formatReportDay(value: string): string {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value)
  if (!match) return value
  return reportDayFormatter.format(new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]), 12))
}

const SOURCES: { key: ReportSource; label: string }[] = [
  { key: 'sales', label: 'Transaksi' },
  { key: 'cashflow', label: 'Cashflow' },
]

// Format ringkas untuk label sumbu-Y (mis. 1,2jt / 300rb).
function compact(v: number): string {
  if (v >= 1_000_000) return `${(v / 1_000_000).toFixed(v % 1_000_000 === 0 ? 0 : 1)}jt`
  if (v >= 1_000) return `${Math.round(v / 1_000)}rb`
  return String(v)
}

const chartOptions = computed<ApexOptions>(() => {
  const dark = document.documentElement.classList.contains('dark')
  return {
    chart: {
      toolbar: { show: false },
      fontFamily: 'inherit',
      background: 'transparent',
    },
    theme: { mode: dark ? 'dark' : 'light' },
    // Selalu bedakan seri selain warna melalui label/legend yang terlihat.
    colors: source.value === 'sales' ? ['#3f9c5a'] : ['#3f9c5a', '#e5484d'],
    plotOptions: { bar: { borderRadius: 4, columnWidth: '58%' } },
    dataLabels: { enabled: false },
    grid: { borderColor: dark ? '#27272a' : '#e5e7eb', strokeDashArray: 4 },
    xaxis: {
      categories: chart.value.categories,
      labels: { style: { fontSize: '10px' }, rotate: 0, hideOverlappingLabels: true },
      axisBorder: { show: false },
      axisTicks: { show: false },
    },
    yaxis: {
      labels: { formatter: (v: number) => compact(v), style: { fontSize: '10px' } },
    },
      legend: {
      show: true,
      position: 'top',
      horizontalAlign: 'right',
      fontSize: '12px',
    },
    tooltip: {
      theme: dark ? 'dark' : 'light',
      y: { formatter: (v: number) => formatRupiah(v) },
    },
  }
})

// Konfigurasi export mengikuti sumber aktif — reuse buildExport yang sudah ada.
const exportConfig = computed(() =>
  source.value === 'sales'
    ? { title: 'Export Transaksi', filenameBase: 'transaksi', buildSheets: sales.buildExport }
    : { title: 'Export Cashflow', filenameBase: 'cashflow', buildSheets: cashflow.buildExport },
)

const exportOpen = ref(false)
const pdfBusy = ref(false)
const pdfError = ref('')

async function exportPdf() {
  if (pdfBusy.value) return
  pdfBusy.value = true
  pdfError.value = ''
  try {
    await exportMonthlyReportPdf({
      filename: `laporan-bulanan-${rangeLabel(range.value).replace(/[^a-zA-Z0-9]+/g, '-')}.pdf`,
      storeName: account.currentStore?.name ?? 'Toko aktif',
      report: cloudReport.value ?? deviceMonthlyReport.value,
      localPending: localPending.value,
      source: cloudReport.value ? 'server' : 'device',
    })
  } catch (e) {
    pdfError.value = e instanceof Error ? e.message : 'Gagal mengekspor laporan PDF.'
  } finally {
    pdfBusy.value = false
  }
}

onMounted(() => { void reports.load() })
watch(() => account.currentStoreId, () => { void reports.load() })
</script>

<template>
  <div class="pb-6">
    <AppHeader title="Laporan" :subtitle="`Ringkasan · ${trendLabel}`" back>
      <template #actions>
        <button
          class="flex size-9 items-center justify-center rounded-full text-foreground hover:bg-accent"
          aria-label="Export Excel"
          @click="exportOpen = true"
        >
          <Download class="size-5" />
        </button>
        <button
          type="button"
          class="rounded-full border border-border px-3 py-2 text-xs font-semibold text-foreground hover:bg-accent disabled:opacity-50"
          :disabled="pdfBusy"
          @click="exportPdf"
        >
          {{ pdfBusy ? 'Menyiapkan PDF…' : cloudReport ? 'Export laporan PDF' : 'Export PDF data perangkat' }}
        </button>
      </template>
    </AppHeader>

    <MonthlyPeriodFilter :model-value="range" @update:model-value="reports.setRange($event)" />

    <section class="space-y-3 p-4" aria-label="Ringkasan pemasukan penjualan">
      <div class="flex flex-wrap items-center justify-between gap-2 px-1">
        <div>
          <p class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Ringkasan periode</p>
          <p class="mt-1 text-xs text-muted-foreground">{{ trendLabel }} · {{ formatDate(range.from) }} – {{ formatDate(range.to) }}</p>
        </div>
        <span v-if="reportGeneratedAt" class="text-[11px] text-muted-foreground">Diperbarui {{ reportGeneratedAt }}</span>
      </div>

      <div
        v-if="loading"
        role="status"
        class="flex items-start gap-2 rounded-xl border border-border bg-card p-3 text-xs text-muted-foreground"
      >
        <Cloud class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
        <span>Memuat laporan untuk outlet dan periode terpilih…</span>
      </div>
      <div
        v-else-if="cloudReport"
        role="status"
        class="flex items-start gap-2 rounded-xl border border-success/30 bg-success/5 p-3 text-xs text-foreground"
      >
        <Cloud class="mt-0.5 size-4 shrink-0 text-success" aria-hidden="true" />
        <span>Angka utama berasal dari server outlet aktif. Refund yang tercatat dikurangkan; Void tidak dihitung sebagai penjualan.</span>
      </div>
      <div
        v-else
        role="status"
        class="flex items-start gap-2 rounded-xl border border-warning/40 bg-warning/10 p-3 text-xs text-foreground"
      >
        <CloudOff class="mt-0.5 size-4 shrink-0 text-warning-foreground" aria-hidden="true" />
        <span>Angka sementara dari perangkat ini, belum diverifikasi server. {{ reportError }}</span>
      </div>

      <div class="rounded-2xl bg-gradient-to-br from-hero to-hero/90 p-4 text-hero-foreground sm:p-5">
        <div class="flex items-center gap-2 text-xs opacity-90">
          <ShoppingCart class="size-4" aria-hidden="true" />
          <span>Penjualan bersih</span>
          <span class="rounded-full bg-white/15 px-2 py-0.5 text-[10px]">Penjualan − refund</span>
        </div>
        <p class="mt-2 text-2xl font-bold tabular-nums sm:text-3xl">{{ formatRupiah(reportSummary.net) }}</p>
        <p class="mt-1 text-xs opacity-85">{{ reportSummary.completed_orders }} transaksi selesai pada periode ini</p>
      </div>

      <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
        <div class="rounded-2xl border border-border bg-card p-4">
          <p class="text-xs text-muted-foreground">Total penjualan</p>
          <p class="mt-1 text-base font-bold tabular-nums">{{ formatRupiah(reportSummary.gross) }}</p>
        </div>
        <div class="rounded-2xl border border-border bg-card p-4">
          <p class="text-xs text-muted-foreground">Refund tercatat</p>
          <p class="mt-1 text-base font-bold tabular-nums">{{ formatRupiah(reportSummary.refunds_confirmed) }}</p>
        </div>
        <div class="rounded-2xl border border-border bg-card p-4">
          <p class="text-xs text-muted-foreground">Void · {{ reportSummary.void_count }} transaksi</p>
          <p class="mt-1 text-base font-bold tabular-nums">{{ formatRupiah(reportSummary.void_total) }}</p>
        </div>
        <div class="rounded-2xl border border-border bg-card p-4">
          <p class="flex items-center gap-1 text-xs text-muted-foreground"><ArrowDownLeft class="size-3.5 text-success" aria-hidden="true" /> Arus kas masuk</p>
          <p class="mt-1 text-base font-bold text-success tabular-nums">{{ formatRupiah(reportCashflow.income) }}</p>
        </div>
        <div class="rounded-2xl border border-border bg-card p-4">
          <p class="flex items-center gap-1 text-xs text-muted-foreground"><ArrowUpRight class="size-3.5 text-destructive" aria-hidden="true" /> Arus kas keluar</p>
          <p class="mt-1 text-base font-bold text-destructive tabular-nums">{{ formatRupiah(reportCashflow.expense) }}</p>
        </div>
        <div class="rounded-2xl border border-border bg-card p-4">
          <p class="text-xs text-muted-foreground">Arus kas bersih</p>
          <p class="mt-1 text-base font-bold tabular-nums">{{ formatRupiah(reportCashflow.net) }}</p>
        </div>
      </div>

      <div v-if="localPending.count" class="flex items-start gap-2 rounded-xl border border-warning/40 bg-warning/10 p-3 text-xs text-foreground">
        <Info class="mt-0.5 size-4 shrink-0 text-warning-foreground" aria-hidden="true" />
        <span>{{ localPending.count }} transaksi lokal senilai {{ formatRupiah(localPending.gross) }} menunggu sinkronisasi; nominal ini belum masuk angka server.</span>
      </div>
    </section>

    <p v-if="pdfError" role="alert" class="px-4 pb-3 text-sm text-destructive">{{ pdfError }}</p>

    <!-- Grafik rentang terpilih -->
    <section class="border-t border-border">
      <div class="flex items-center justify-between px-4 pt-4">
        <p class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
          Grafik Tren
        </p>
        <!-- Toggle sumber data -->
        <div class="flex gap-1 rounded-full border border-border p-0.5">
          <button
            v-for="opt in SOURCES"
            :key="opt.key"
            type="button"
            class="rounded-full px-3 py-1 text-xs font-medium transition"
            :class="
              source === opt.key
                ? 'bg-primary text-primary-foreground'
                : 'text-muted-foreground active:bg-accent'
            "
            @click="reports.setSource(opt.key)"
          >
            {{ opt.label === 'Transaksi' ? 'Penjualan bersih' : 'Arus kas' }}
          </button>
        </div>
      </div>

      <div class="p-3">
        <VueApexCharts
          v-if="hasChartData"
          type="bar"
          :height="290"
          :options="chartOptions"
          :series="chart.series"
        />
        <EmptyState
          v-else
          :icon="BarChart3"
          title="Belum ada data"
          :description="`Tidak ada ${source === 'sales' ? 'penjualan' : 'catatan kas'} pada rentang ${trendLabel.toLowerCase()}.`"
        />
      </div>
    </section>

    <section class="space-y-3 border-t border-border p-4" aria-label="Rincian laporan harian">
      <div>
        <h2 class="text-sm font-semibold">Rincian harian</h2>
        <p class="mt-1 text-xs text-muted-foreground">Void ditampilkan terpisah dan tidak menambah total penjualan.</p>
      </div>

      <div class="space-y-2 lg:hidden">
        <article v-for="row in reportDaily" :key="row.date" class="rounded-xl border border-border bg-card p-3">
          <div class="flex items-center justify-between gap-3">
            <p class="text-sm font-semibold">{{ formatReportDay(row.date) }}</p>
            <p class="text-sm font-bold tabular-nums">{{ formatRupiah(row.net) }}</p>
          </div>
          <div class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-xs text-muted-foreground">
            <span>Penjualan · {{ formatRupiah(row.gross) }}</span>
            <span>Refund · {{ formatRupiah(row.refunds_confirmed) }}</span>
            <span>{{ row.completed_orders }} transaksi selesai</span>
            <span>Void · {{ row.void_count }} transaksi</span>
          </div>
        </article>
        <p v-if="!reportDaily.length" class="rounded-xl border border-dashed border-border p-4 text-center text-sm text-muted-foreground">Belum ada data pada periode ini.</p>
      </div>

      <div class="hidden overflow-x-auto rounded-xl border border-border lg:block">
        <table class="w-full text-left text-sm">
          <thead class="bg-muted/40 text-xs text-muted-foreground">
            <tr>
              <th class="px-4 py-3 font-medium">Tanggal</th>
              <th class="px-4 py-3 text-right font-medium">Selesai</th>
              <th class="px-4 py-3 text-right font-medium">Penjualan</th>
              <th class="px-4 py-3 text-right font-medium">Refund</th>
              <th class="px-4 py-3 text-right font-medium">Penjualan bersih</th>
              <th class="px-4 py-3 text-right font-medium">Void</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in reportDaily" :key="row.date" class="border-t border-border">
              <td class="px-4 py-3">{{ formatReportDay(row.date) }}</td>
              <td class="px-4 py-3 text-right tabular-nums">{{ row.completed_orders }}</td>
              <td class="px-4 py-3 text-right tabular-nums">{{ formatRupiah(row.gross) }}</td>
              <td class="px-4 py-3 text-right tabular-nums">{{ formatRupiah(row.refunds_confirmed) }}</td>
              <td class="px-4 py-3 text-right font-semibold tabular-nums">{{ formatRupiah(row.net) }}</td>
              <td class="px-4 py-3 text-right tabular-nums">{{ row.void_count }}</td>
            </tr>
            <tr v-if="!reportDaily.length"><td colspan="6" class="px-4 py-6 text-center text-muted-foreground">Belum ada data pada periode ini.</td></tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-if="cloudReport" class="space-y-3 border-t border-border p-4" aria-label="Ringkasan metode pembayaran">
      <div>
        <h2 class="text-sm font-semibold">Metode pembayaran</h2>
        <p class="mt-1 text-xs text-muted-foreground">Sesuai alokasi transaksi tersinkron.</p>
      </div>
      <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
        <article v-for="item in cloudReport.payment_mix" :key="item.method" class="flex items-center justify-between gap-3 rounded-xl border border-border bg-card p-3">
          <div><p class="text-sm font-medium">{{ item.method }}</p><p class="text-xs text-muted-foreground">{{ item.count }} alokasi</p></div>
          <p class="text-sm font-semibold tabular-nums">{{ formatRupiah(item.total) }}</p>
        </article>
        <p v-if="!cloudReport.payment_mix.length" class="text-sm text-muted-foreground">Belum ada rincian pembayaran.</p>
      </div>
    </section>

    <details class="border-t border-border px-4 py-3">
      <summary class="cursor-pointer py-2 text-sm font-medium">Ringkasan hari ini · {{ todayLabel }}</summary>
      <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3">
        <div class="rounded-xl border border-border bg-card p-3"><p class="text-xs text-muted-foreground">Penjualan</p><p class="mt-1 font-semibold tabular-nums">{{ formatRupiah(todaySalesSummary.total) }}</p><p class="text-xs text-muted-foreground">{{ todaySalesSummary.count }} transaksi</p></div>
        <div class="rounded-xl border border-border bg-card p-3"><p class="text-xs text-muted-foreground">Kas masuk</p><p class="mt-1 font-semibold text-success tabular-nums">{{ formatRupiah(todayCashflow.income) }}</p></div>
        <div class="rounded-xl border border-border bg-card p-3"><p class="text-xs text-muted-foreground">Kas keluar</p><p class="mt-1 font-semibold text-destructive tabular-nums">{{ formatRupiah(todayCashflow.expense) }}</p></div>
      </div>
    </details>

    <ExportDialog
      v-model:open="exportOpen"
      :title="exportConfig.title"
      :filename-base="exportConfig.filenameBase"
      :initial-range="range"
      :build-sheets="exportConfig.buildSheets"
    />
  </div>
</template>
