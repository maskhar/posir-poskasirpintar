import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { getDb } from '@/db/sqlite'
import { SaleRepository, type DatedSale } from '@/repositories/sale.repo'
import { CashflowEntryRepository } from '@/repositories/cashflowEntry.repo'
import type { CashflowEntry } from '@/db/types'
import { presetRange, type DateRange } from '@/lib/dateRange'
import { dayKey, startOfDay } from '@/lib/datetime'
import { useAccountStore } from '@/stores/account'
import { readVerifiedRefunds } from '@/services/refundReceipts'
import type { MonthlyReportDailyRow, MonthlyReportResponse } from '@/services/api/client'

/** Sumber data grafik tren: transaksi penjualan atau catatan kas. */
export type ReportSource = 'sales' | 'cashflow'

interface ChartSeries {
  name: string
  data: number[]
}

export const useReportsStore = defineStore('reports', () => {
  // Sumber grafik tren (KPI hari ini selalu tampil dua-duanya).
  const source = ref<ReportSource>('sales')
  // Rentang untuk grafik tren (KPI hari ini TIDAK ikut rentang ini).
  const range = ref<DateRange>(presetRange('month'))
  const loading = ref(false)
  const cloudReport = ref<MonthlyReportResponse | null>(null)
  const reportError = ref<string | null>(null)
  const localPending = ref({ count: 0, gross: 0 })
  let reportRequest = 0

  // Data "hari ini" untuk kartu KPI — independen dari `range`.
  const todaySales = ref<DatedSale[]>([])
  const todayCash = ref<CashflowEntry[]>([])
  // Data rentang aktif untuk grafik tren.
  const rangeSales = ref<DatedSale[]>([])
  const rangeCash = ref<CashflowEntry[]>([])

  function saleRepo() {
    return new SaleRepository(getDb())
  }
  function cashRepo() {
    return new CashflowEntryRepository(getDb())
  }

  function formatDayKey(key: string): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(key)
    if (!match) return key
    const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]), 12)
    return `${String(date.getDate()).padStart(2, '0')}/${String(date.getMonth() + 1).padStart(2, '0')}`
  }

  async function loadRange(r: DateRange) {
    const requestId = ++reportRequest
    cloudReport.value = null
    reportError.value = null
    const [rs, rc] = await Promise.all([
      saleRepo().listBetween(r.from, r.to, 100000),
      cashRepo().listBetween(r.from, r.to, 100000),
    ])
    if (requestId !== reportRequest) return
    rangeSales.value = rs
    rangeCash.value = rc

    const db = getDb()
    const pendingRows = await db.query<{ id: string; total: number }>(
      `SELECT s.id, s.total
       FROM sales AS s
       WHERE s.deleted_at IS NULL AND s.status = 'completed' AND s.sold_at BETWEEN ? AND ?
         AND (s.dirty = 1 OR EXISTS (
           SELECT 1 FROM outbox AS o WHERE o.entity = 'sales' AND o.entity_id = s.id
             AND o.status IN ('pending', 'failed')
         ))`,
      [r.from, r.to],
    )
    if (requestId !== reportRequest) return
    localPending.value = {
      count: pendingRows.length,
      gross: pendingRows.reduce((sum, row) => sum + Number(row.total || 0), 0),
    }

    const account = useAccountStore()
    const storeId = account.currentStoreId
    if (!account.isAuthenticated || !storeId) {
      cloudReport.value = null
      reportError.value = 'Login dan outlet aktif diperlukan untuk memuat angka tersinkron.'
      return
    }
    try {
      const result = await account.api.monthlyReport(dayKey(r.from), dayKey(r.to))
      // Jangan pasang laporan outlet A setelah akun berpindah ke outlet B.
      if (requestId !== reportRequest || account.currentStoreId !== storeId) return
      cloudReport.value = result
      reportError.value = null
    } catch (error) {
      if (requestId !== reportRequest || account.currentStoreId !== storeId) return
      cloudReport.value = null
      reportError.value = error instanceof Error ? error.message : 'Laporan cloud tidak dapat dimuat.'
    }
  }

  async function load() {
    loading.value = true
    try {
      const today = presetRange('today')
      const [ts, tc] = await Promise.all([
        saleRepo().listBetween(today.from, today.to, 100000),
        cashRepo().listBetween(today.from, today.to, 100000),
      ])
      todaySales.value = ts
      todayCash.value = tc
      await loadRange(range.value)
    } finally {
      loading.value = false
    }
  }

  // Ganti sumber grafik — tak perlu query ulang (kedua dataset sudah dimuat).
  function setSource(s: ReportSource) {
    source.value = s
  }

  async function setRange(r: DateRange) {
    range.value = r
    loading.value = true
    try {
      await loadRange(r)
    } finally {
      loading.value = false
    }
  }

  const reportSummary = computed(() => {
    if (cloudReport.value) return cloudReport.value.summary
    const completed = rangeSales.value.filter((sale) => sale.status === 'completed')
    const gross = completed.reduce((sum, sale) => sum + sale.total, 0)
    const refunds = readVerifiedRefunds(useAccountStore().currentStoreId)
      .filter((refund) => {
        const time = Date.parse(refund.refunded_at)
        return Number.isFinite(time) && time >= range.value.from && time <= range.value.to
      })
      .reduce((sum, refund) => sum + refund.amount, 0)
    const voided = rangeSales.value.filter((sale) => sale.status === 'void')
    return {
      gross,
      refunds_confirmed: refunds,
      refunds_pending: 0,
      net: gross - refunds,
      completed_orders: completed.length,
      void_count: voided.length,
      void_total: voided.reduce((sum, sale) => sum + sale.total, 0),
    }
  })

  const reportDaily = computed<MonthlyReportDailyRow[]>(() => {
    if (cloudReport.value) return cloudReport.value.daily
    const daily = new Map<string, MonthlyReportDailyRow>()
    for (const day of dayList(range.value).map((ms) => dayKey(ms))) {
      daily.set(day, { date: day, gross: 0, refunds_confirmed: 0, net: 0, completed_orders: 0, void_count: 0, void_total: 0 })
    }
    for (const sale of rangeSales.value) {
      if (!sale.sold_at) continue
      const row = daily.get(dayKey(sale.sold_at))
      if (!row) continue
      if (sale.status === 'completed') {
        row.gross += sale.total
        row.completed_orders++
      } else if (sale.status === 'void') {
        // Cloud groups Void by the time it was performed, not the original sale time.
        const voidDate = sale.voided_at ? dayKey(Date.parse(sale.voided_at)) : null
        const voidRow = voidDate ? daily.get(voidDate) : undefined
        if (voidRow) {
          voidRow.void_count++
          voidRow.void_total = (voidRow.void_total ?? 0) + sale.total
        }
      }
    }
    for (const refund of readVerifiedRefunds(useAccountStore().currentStoreId)) {
      const time = Date.parse(refund.refunded_at)
      if (!Number.isFinite(time) || time < range.value.from || time > range.value.to) continue
      const row = daily.get(dayKey(time))
      if (row) row.refunds_confirmed += refund.amount
    }
    return [...daily.values()].map((row) => ({ ...row, net: row.gross - row.refunds_confirmed }))
  })

  const reportCashflow = computed(() => {
    if (cloudReport.value) return cloudReport.value.cashflow
    // Device totals remain available for the selected month, including months
    // with no cash entries today. `todayCash` is only for today's KPI cards.
    const income = rangeCash.value.filter((entry) => entry.direction === 'debit').reduce((sum, entry) => sum + entry.amount, 0)
    const expense = rangeCash.value.filter((entry) => entry.direction === 'credit').reduce((sum, entry) => sum + entry.amount, 0)
    return { income, expense, net: income - expense }
  })

  // ── KPI hari ini ────────────────────────────────────────────────────────────
  const todaySalesSummary = computed(() => {
    const rows = todaySales.value.filter((s) => s.status === 'completed')
    return {
      total: rows.reduce((sum, s) => sum + s.total, 0),
      count: rows.length,
    }
  })

  const todayCashflow = computed(() => {
    let income = 0
    let expense = 0
    for (const e of todayCash.value) {
      if (e.direction === 'debit') income += e.amount
      else expense += e.amount
    }
    return { income, expense, net: income - expense }
  })

  // ── Grafik tren ─────────────────────────────────────────────────────────────
  // Daftar hari (start-of-day) dalam rentang, termasuk hari kosong.
  function dayList(r: DateRange): number[] {
    const days: number[] = []
    let cur = startOfDay(r.from)
    let guard = 0
    while (cur <= r.to && guard < 400) {
      days.push(cur)
      const d = new Date(cur)
      d.setDate(d.getDate() + 1)
      cur = startOfDay(d.getTime())
      guard++
    }
    return days
  }

  const chart = computed<{ categories: string[]; series: ChartSeries[] }>(() => {
    const days = dayList(range.value)
    const categories = days.map((ms) => {
      const d = new Date(ms)
      return `${String(d.getDate()).padStart(2, '0')}/${String(d.getMonth() + 1).padStart(2, '0')}`
    })
    const idx = new Map<string, number>()
    days.forEach((ms, i) => idx.set(dayKey(ms), i))

    if (source.value === 'sales') {
      if (cloudReport.value) {
        const reportDays = cloudReport.value.daily
        const daily = new Map(reportDays.map((row) => [row.date, row.net]))
        return {
          categories: reportDays.map((row) => formatDayKey(row.date)),
          series: [{ name: 'Penjualan bersih', data: reportDays.map((row) => daily.get(row.date) ?? 0) }],
        }
      }
      const data = new Array(days.length).fill(0)
      for (const s of rangeSales.value) {
        if (s.status !== 'completed') continue
        const i = idx.get(dayKey(s.sold_at))
        if (i !== undefined) data[i] += s.total
      }
      return { categories, series: [{ name: 'Penjualan', data }] }
    }

    const income = new Array(days.length).fill(0)
    const expense = new Array(days.length).fill(0)
    if (cloudReport.value?.cashflow.daily) {
      const dailyRows = cloudReport.value.cashflow.daily
      const rows = new Map(dailyRows.map((row) => [row.date, row]))
      return {
        categories: dailyRows.map((row) => formatDayKey(row.date)),
        series: [
          { name: 'Pemasukan kas', data: dailyRows.map((row) => rows.get(row.date)?.income ?? 0) },
          { name: 'Pengeluaran kas', data: dailyRows.map((row) => rows.get(row.date)?.expense ?? 0) },
        ],
      }
    }
    for (const e of rangeCash.value) {
      const i = idx.get(dayKey(e.occurred_at))
      if (i === undefined) continue
      if (e.direction === 'debit') income[i] += e.amount
      else expense[i] += e.amount
    }
    return {
      categories,
      series: [
        { name: 'Pemasukan', data: income },
        { name: 'Pengeluaran', data: expense },
      ],
    }
  })

  const hasChartData = computed(() =>
    chart.value.series.some((s) => s.data.some((v) => v > 0)),
  )

  return {
    source,
    range,
    loading,
    todaySalesSummary,
    todayCashflow,
    cloudReport,
    reportError,
    localPending,
    rangeSales,
    rangeCash,
    reportSummary,
    reportDaily,
    reportCashflow,
    chart,
    hasChartData,
    load,
    setSource,
    setRange,
  }
})
