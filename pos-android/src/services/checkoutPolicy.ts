import { Network } from '@capacitor/network'
import { Capacitor, registerPlugin } from '@capacitor/core'
import type { Db } from '@/db/types'
import { CheckoutError } from '@/services/checkout.contract'
import { isLeaseFresh } from '@/services/checkoutRules'
const LEASE_BOOT = 'cloud_checkout_lease_boot'
const LEASE_ELAPSED = 'cloud_checkout_lease_elapsed'
const PRODUCT_PULL_READY = 'cloud_checkout_product_pull_ready'

interface BootClock { bootCount: number; elapsedMs: number }
const clockPlugin = registerPlugin<{ read(): Promise<BootClock> }>('CheckoutClock')

async function readClock(): Promise<BootClock> {
  if (!Capacitor.isNativePlatform()) {
    // Browser previews cannot establish a reboot-safe monotonic lease.
    throw new CheckoutError({ kind: 'invalid-input', reason: 'Jam aman tidak tersedia. Gunakan aplikasi Android dan sinkronkan kembali.' })
  }
  try {
    const clock = await clockPlugin.read()
    if (!Number.isSafeInteger(clock.bootCount) || !Number.isFinite(clock.elapsedMs) || clock.elapsedMs < 0) throw new Error('Invalid clock')
    return clock
  } catch {
    throw new CheckoutError({ kind: 'invalid-input', reason: 'Jam aman tidak tersedia. Sinkronkan kembali sebelum checkout.' })
  }
}

async function localValue(db: Db, key: string): Promise<string | null> {
  const rows = await db.query<{ value: string }>('SELECT value FROM settings WHERE key = ?', [key])
  return rows[0]?.value ?? null
}

async function saveLocal(db: Db, key: string, value: string): Promise<void> {
  await db.run(`INSERT INTO settings (key, value, updated_at, dirty, sync_version)
    VALUES (?, ?, ?, 0, 0)
    ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at, dirty = 0`,
  [key, value, Date.now()])
}

/** A new offline interval invalidates the previous online stock snapshot. */
export async function invalidateProductPull(db: Db): Promise<void> {
  await saveLocal(db, PRODUCT_PULL_READY, '0')
}

/** Call only after a fully successful server pull, including products. */
export async function markProductPull(db: Db): Promise<void> {
  const clock = await readClock()
  const network = await Network.getStatus()
  if (!network.connected) return
  await saveLocal(db, LEASE_BOOT, String(clock.bootCount))
  await saveLocal(db, LEASE_ELAPSED, String(clock.elapsedMs))
  await saveLocal(db, PRODUCT_PULL_READY, '1')
}

export interface CloudCheckoutState { offline: boolean; productPullReady: boolean }

/** Validate a persisted, reboot-safe lease before entering a checkout transaction. */
export async function cloudCheckoutState(db: Db): Promise<CloudCheckoutState> {
  const clock = await readClock()
  const [boot, elapsed, ready, network] = await Promise.all([
    localValue(db, LEASE_BOOT), localValue(db, LEASE_ELAPSED),
    localValue(db, PRODUCT_PULL_READY), Network.getStatus(),
  ])
  const lastElapsed = elapsed === null ? NaN : Number(elapsed)
  if (!isLeaseFresh(Number(boot), lastElapsed, clock.bootCount, clock.elapsedMs)) {
    throw new CheckoutError({ kind: 'invalid-input', reason: 'Sinkronisasi lebih dari 60 menit atau perangkat dimulai ulang. Sinkronkan sebelum checkout.' })
  }
  if (!network.connected) {
    await invalidateProductPull(db)
    return { offline: true, productPullReady: false }
  }
  return { offline: false, productPullReady: ready === '1' }
}

/** A connected network is not proof of fresh server stock. Pull before each online sale. */
export async function prepareCloudCheckout(
  db: Db,
  ensureAuthoritativePull?: () => Promise<boolean>,
): Promise<boolean> {
  const network = await Network.getStatus()
  if (network.connected) {
    if (!ensureAuthoritativePull) {
      throw new CheckoutError({ kind: 'invalid-input', reason: 'Kasir Cloud harus login sebelum menggunakan POS Cloud.' })
    }
    let freshPull = false
    try {
      freshPull = await ensureAuthoritativePull()
    } catch (error) {
      if (error instanceof CheckoutError) throw error
    }
    if (!freshPull) {
      throw new CheckoutError({ kind: 'invalid-input', reason: 'Sinkronisasi gagal. Checkout online ditahan sampai stok berhasil diperbarui.' })
    }
    const state = await cloudCheckoutState(db)
    if (!state.productPullReady || state.offline) {
      throw new CheckoutError({ kind: 'invalid-input', reason: 'Stok belum diperbarui dari server. Coba lagi.' })
    }
    return false
  }
  const state = await cloudCheckoutState(db)
  if (!state.offline) {
    throw new CheckoutError({ kind: 'invalid-input', reason: 'Status jaringan berubah. Coba checkout lagi.' })
  }
  return true
}
