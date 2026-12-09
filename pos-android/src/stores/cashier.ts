import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { Network } from '@capacitor/network'
import { getDb } from '@/db/sqlite'
import { CashierSessionRepository, type SessionCashSummary, type SessionRefundSummary } from '@/repositories/cashierSession.repo'
import { CashierService } from '@/services/cashier.service'
import type { CashierSession } from '@/db/types'
import { useAccountStore } from '@/stores/account'
import { validateSessionReport } from '@/lib/cashierSessionReport'
import { SaleRepository } from '@/repositories/sale.repo'

export const useCashierStore = defineStore('cashier', () => {
  const current = ref<CashierSession | null>(null)
  const recent = ref<CashierSession[]>([])
  const summary = ref<SessionCashSummary | null>(null)
  const loading = ref(false)
  const reportLoading = ref(false)
  const reportComplete = ref(false)
  const reportWarning = ref<string | null>(null)
  let summaryRequestRevision = 0

  const isOpen = computed(() => !!current.value)

  function repo() {
    return new CashierSessionRepository(getDb())
  }
  function service() {
    return new CashierService(getDb())
  }

  /** Muat sesi aktif + ringkasan uangnya. */
  async function load() {
    loading.value = true
    try {
      current.value = await repo().current()
      await refreshSummary()
    } finally {
      loading.value = false
    }
  }

  async function loadRecent(limit = 30) {
    recent.value = await repo().listRecent(limit)
  }

  /** Refresh ringkasan sesi terbuka (dipanggil ulang setelah ada transaksi). */
  async function refreshSummary() {
    const revision = ++summaryRequestRevision
    if (current.value) {
      const refreshed = await repo().findById(current.value.id)
      if (revision !== summaryRequestRevision) return
      if (refreshed) current.value = refreshed
    }
    const session = current.value
    if (!session) {
      summary.value = null
      reportComplete.value = false
      reportWarning.value = null
      reportLoading.value = false
      return
    }

    reportLoading.value = true
    let refunds: SessionRefundSummary[] = []
    reportComplete.value = false
    reportWarning.value = null
    try {
      // Render local gross sales/void cash first. Server report verifies audit,
      // historical refunds, and post-close corrections when available.
      const localSummary = await service().summary(session)
      if (revision !== summaryRequestRevision) return
      summary.value = localSummary
      const account = useAccountStore()
      const network = await Network.getStatus()
      if (!network.connected || !account.isAuthenticated || !account.currentStoreId) {
        throw new Error('Laporan sesi memakai data perangkat; sambungkan akun dan internet untuk verifikasi server.')
      }
      if (session.dirty === 1) {
        throw new Error('Sesi kasir belum tersinkron ke server. Sinkronkan sesi lalu muat ulang laporan.')
      }

      const localSales = await new SaleRepository(getDb()).listForSession(session.id)
      const report = await account.api.cashierSessionReport(session.id)
      validateSessionReport(report, session, localSales)
      const verifiedRefunds: SessionRefundSummary[] = []
      for (const refund of report.refunds) {
        if (typeof refund.id !== 'string' || !refund.id || typeof refund.sale_id !== 'string' || !refund.sale_id
          || typeof refund.refunded_at !== 'string' || !refund.refunded_at
          || !Number.isSafeInteger(refund.amount) || refund.amount < 1
          || !['cash', 'qris', 'transfer', 'edc'].includes(refund.method)) {
          throw new Error('Rincian refund historis server tidak valid.')
        }
        verifiedRefunds.push({ amount: refund.amount, method: refund.method })
      }
      const verifiedSummary = await service().summary(session, verifiedRefunds)
      if (verifiedSummary.voidCount !== report.void_count || verifiedSummary.voidTotal !== report.void_total
        || verifiedSummary.cashReturnedTotal !== report.cash_returned_total
        || verifiedSummary.salesCount !== report.summary.orders_count || verifiedSummary.salesTotal !== report.summary.revenue
        || (session.status === 'closed' && verifiedSummary.expectedCash !== report.summary.expected_cash)) {
        throw new Error('Ringkasan Void atau kas aktual tidak cocok dengan laporan server.')
      }
      refunds = verifiedRefunds
      if (revision === summaryRequestRevision) reportComplete.value = true
    } catch (error) {
      if (revision === summaryRequestRevision) {
        reportWarning.value = error instanceof Error ? error.message : 'Laporan sesi belum dapat diverifikasi.'
      }
    } finally {
      try {
        const finalSummary = await service().summary(session, refunds)
        if (revision === summaryRequestRevision) summary.value = finalSummary
      } finally {
        if (revision === summaryRequestRevision) reportLoading.value = false
      }
    }
  }

  async function open(openingCash: number, note?: string, openedBy?: string | null) {
    current.value = await service().open({ openingCash, note: note ?? null, openedBy: openedBy ?? null })
    await refreshSummary()
    await loadRecent()
    return current.value
  }

  async function close(countedCash: number, note?: string, finalSummary?: SessionCashSummary) {
    if (!current.value) throw new Error('Tidak ada sesi terbuka')
    const closed = await service().close({
      sessionId: current.value.id,
      countedCash,
      note: note ?? undefined,
      ...(finalSummary ? { summary: finalSummary } : {}),
    })
    current.value = null
    summary.value = null
    await loadRecent()
    return closed
  }

  return {
    current,
    recent,
    summary,
    loading,
    reportLoading,
    reportComplete,
    reportWarning,
    isOpen,
    load,
    loadRecent,
    refreshSummary,
    open,
    close,
  }
})
