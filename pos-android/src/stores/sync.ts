import { defineStore } from 'pinia'
import { ref } from 'vue'
import { getDb } from '@/db/sqlite'
import { OutboxRepository } from '@/repositories/outbox.repo'
import type { FailedOutboxChange } from '@/repositories/outbox.repo'
import { SyncEngine } from '@/services/sync/SyncEngine'
import type { SyncStatus } from '@/services/sync/types'
import { useAccountStore } from '@/stores/account'
import { nowMs } from '@/lib/datetime'
import { Network } from '@capacitor/network'
import { App as CapacitorApp } from '@capacitor/app'
import { processPaymentEvidenceQueue } from '@/services/paymentEvidence.service'
import { useSettingsStore } from '@/stores/settings'
import { attachResumeSyncTriggers, flushIsComplete, singleFlight, waitWithin } from '@/services/sync/trigger'
import { SYNC_ENTITIES } from '@/services/sync/applyPull'

interface OutboxCount {
  readonly n: number
}

/**
 * Orkestrasi sync di level UI: bungkus SyncEngine, ekspos status + jumlah
 * pending + waktu sync terakhir. Auto-trigger saat online kembali.
 */
export const useSyncStore = defineStore('sync', () => {
  const account = useAccountStore()

  const status = ref<SyncStatus>('disabled')
  const pending = ref(0)
  const failedChanges = ref<FailedOutboxChange[]>([])
  const failedCount = ref(0)
  const evidencePending = ref(0)
  const evidenceError = ref<string | null>(null)
  const lastError = ref<string | null>(null)
  const lastSyncedAt = ref<number | null>(null)
  let netHandle: { remove: () => Promise<void> } | null = null
  let removeResumeTriggers: (() => Promise<void>) | null = null
  let startPromise: Promise<void> | null = null

  async function refreshPending(): Promise<void> {
    const db = getDb()
    const outbox = new OutboxRepository(db)
    await outbox.recoverMissingDirty(SYNC_ENTITIES)
    const [pendingCount, failedRows, failedCountRows] = await Promise.all([
      outbox.countPending(),
      outbox.failed(3),
      db.query<OutboxCount>(`SELECT COUNT(*) AS n FROM outbox WHERE status = 'failed'`),
    ])

    pending.value = pendingCount
    const evidenceRows = await db.query<OutboxCount>("SELECT COUNT(*) AS n FROM payment_evidence_queue WHERE status != 'uploaded'")
    evidencePending.value = evidenceRows[0]?.n ?? 0
    failedChanges.value = failedRows
    failedCount.value = failedCountRows[0]?.n ?? 0
  }

  function refreshStatus(): void {
    status.value = engine.status()
    lastError.value = engine.lastError()
  }

  const refreshAfterCycle = singleFlight(async (): Promise<void> => {
    refreshStatus()
    if (status.value === 'idle') {
      lastSyncedAt.value = nowMs()
      try {
        const storeId = account.currentStoreId
        const settings = useSettingsStore()
        const scopeVersion = settings.storeScopeVersion
        if (storeId && account.isAuthenticated && !account.isRecoveryRequired) {
          const cloudSettings = await account.api.posSettings(storeId)
          if (String(cloudSettings.store_id) === storeId
            && account.currentStoreId === storeId
            && settings.storeScopeVersion === scopeVersion) {
            await settings.applyCloudQris(cloudSettings.qris_payload, scopeVersion)
            await settings.applyCloudReceipt(cloudSettings.receipt_settings, scopeVersion)
            await settings.applyCloudReceiptLogo(cloudSettings.receipt_logo_url, scopeVersion)
            await settings.applyCloudCheckout(cloudSettings.checkout_settings, cloudSettings.active_vouchers, scopeVersion)
          }
        }
      } catch { /* Settings sync is additive; data sync remains successful if unavailable. */ }
      try {
        const result = await processPaymentEvidenceQueue(account.api)
        evidenceError.value = result.errors.length ? result.errors.map(e => `${e.saleId}: ${e.message}`).join('; ') : null
      } catch (error) {
        evidenceError.value = error instanceof Error ? error.message : String(error)
      }
    }
    await refreshPending()
  })

  const engine = new SyncEngine(
    account.api,
    () => account.isAuthenticated && !!account.currentStoreId && !account.isRecoveryRequired,
    30_000,
    async () => {
      try {
        await refreshAfterCycle()
      } catch (e) {
        lastError.value = e instanceof Error ? e.message : String(e)
      }
    },
  )

  const runSyncNow = singleFlight(async (): Promise<void> => {
    const syncPromise = engine.syncOnce()
    refreshStatus()
    await syncPromise
    await refreshAfterCycle()
  })

  function syncNow(): Promise<void> {
    return runSyncNow()
  }

  async function retryFailed(): Promise<void> {
    const retried = await new OutboxRepository(getDb()).retryFailed()
    if (retried > 0) {
      await syncNow()
      return
    }
    await refreshPending()
  }

  async function flushBeforeLogout(options: { forceSync?: boolean } = {}): Promise<void> {
    const maxAttempts = 3
    const deadline = Date.now() + 20_000
    let completedSync = false

    for (let attempt = 1; attempt <= maxAttempts && Date.now() <= deadline; attempt += 1) {
      await refreshPending()
      if (flushIsComplete({
        pending: pending.value,
        failed: failedCount.value,
        evidence: evidencePending.value,
        forceSync: !!options.forceSync,
        completedSync,
      })) return

      if (!account.isAuthenticated || !account.currentStoreId || account.isRecoveryRequired) {
        throw new Error('Pilih akun dan outlet asal sebelum menyinkronkan antrean perangkat ini. Data lokal tidak dihapus.')
      }

      await waitWithin(
        start(),
        deadline - Date.now(),
        'Persiapan sinkronisasi melewati batas waktu. Tetap login dengan akun dan outlet asal; data lokal tetap tersimpan.',
      )

      let connected = typeof navigator === 'undefined' || navigator.onLine
      try {
        connected = (await Network.getStatus()).connected
      } catch {
        // Capacitor Network may not be available in browser test environments.
      }
      if (!connected) {
        throw new Error('Perangkat sedang offline. Tetap login dengan akun dan outlet asal, sambungkan internet, lalu sinkronkan sebelum keluar.')
      }

      if (failedCount.value > 0) {
        const retried = await new OutboxRepository(getDb()).retryFailed()
        await refreshPending()
        if (retried === 0 && failedCount.value > 0) {
          throw new Error('Ada perubahan gagal yang belum dapat dicoba ulang. Tetap login dengan akun dan outlet asal, lalu periksa Status sinkronisasi. Data lokal tidak dihapus.')
        }
      }

      await waitWithin(
        syncNow(),
        deadline - Date.now(),
        'Sinkronisasi melewati batas waktu. Tetap login dengan akun dan outlet asal; data lokal tetap tersimpan dan proses yang sudah berjalan tidak dihentikan.',
      )
      completedSync = true
      await refreshPending()
      if (flushIsComplete({
        pending: pending.value,
        failed: failedCount.value,
        evidence: evidencePending.value,
        forceSync: false,
        completedSync,
      })) return

      if (failedCount.value > 0) {
        throw new Error(`Server menolak ${failedCount.value} perubahan. Tetap login dengan akun dan outlet asal, lalu periksa Status sinkronisasi. Data lokal tidak dihapus.`)
      }
      if (evidencePending.value > 0 && evidenceError.value) {
        throw new Error('Bukti pembayaran belum terkirim. Tetap login dengan akun dan outlet asal, lalu coba sinkronkan kembali. Data lokal tidak dihapus.')
      }
      if (status.value === 'offline') {
        throw new Error('Koneksi terputus sebelum antrean terkirim. Tetap login dengan akun dan outlet asal, lalu coba lagi saat online. Data lokal tidak dihapus.')
      }
    }

    await refreshPending()
    if (pending.value || failedCount.value || evidencePending.value) {
      throw new Error(`Sinkronisasi belum tuntas setelah ${maxAttempts} percobaan (antre ${pending.value}, gagal ${failedCount.value}, bukti ${evidencePending.value}). Tetap login dengan akun dan outlet asal. Data lokal tidak dihapus.`)
    }
  }

  function flushPending(options: { forceSync?: boolean } = {}): Promise<void> {
    return flushBeforeLogout(options)
  }

  function start(): Promise<void> {
    if (startPromise) return startPromise
    const current = (async () => {
      engine.start()
      refreshStatus()
      await refreshPending()
      if (!netHandle) {
        netHandle = await Network.addListener('networkStatusChange', (s) => {
          if (s.connected) void syncNow()
        })
      }
      if (!removeResumeTriggers) {
        removeResumeTriggers = await attachResumeSyncTriggers(syncNow, CapacitorApp, document)
      }
    })()
    startPromise = current
    void current.finally(() => {
      if (startPromise === current) startPromise = null
    }).catch(() => {})
    return current
  }

  async function stop(): Promise<void> {
    if (startPromise) await startPromise.catch(() => {})
    engine.stop()
    if (netHandle) {
      await netHandle.remove()
      netHandle = null
    }
    if (removeResumeTriggers) {
      await removeResumeTriggers()
      removeResumeTriggers = null
    }
    refreshStatus()
  }

  return {
    status,
    pending,
    failedChanges,
    failedCount,
    evidencePending,
    evidenceError,
    lastError,
    lastSyncedAt,
    refreshPending,
    refreshStatus,
    syncNow,
    retryFailed,
    flushBeforeLogout,
    flushPending,
    start,
    stop,
  }
})
