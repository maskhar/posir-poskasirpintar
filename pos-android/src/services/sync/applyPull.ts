import type { Db } from '@/db/types'
import { persist } from '@/db/sqlite'
import { salesPayloadForApi } from '@/services/paymentAllocations'
import { parseModifierSnapshot } from '@/services/modifierSnapshot'

/** 8 entity yang disync (mirror allowlist server). `settings` device-local. */
export const SYNC_ENTITIES = [
  'categories',
  'products',
  'modifier_groups',
  'modifier_options',
  'product_modifier_groups',
  'media',
  'cashier_sessions',
  'sales',
  'sale_items',
  'cashflow_categories',
  'cashflow_entries',
] as const

export type SyncEntityName = (typeof SYNC_ENTITIES)[number]

const colCache: Record<string, string[]> = {}

/** Kolom nyata tabel (buat whitelist kolom payload server). */
async function tableColumns(db: Db, entity: string): Promise<string[]> {
  if (colCache[entity]) return colCache[entity]
  const info = await db.query<{ name: string }>(`PRAGMA table_info(${entity})`)
  return (colCache[entity] = info.map((c) => c.name))
}

/**
 * Terapkan baris hasil pull ke tabel lokal, **tanpa** menulis outbox (hindari
 * echo loop). Aturan:
 * - Baris lokal `dirty=1` (belum ke-push) → dibiarkan menang (defer konflik).
 * - Selain itu, last-write-wins by `updated_at` (server ≤ lokal → dilewati).
 * - Baris yang diterapkan di-set `dirty=0`.
 * Kolom payload di-whitelist ke kolom tabel supaya aman.
 */
export async function applyPulledRows(
  db: Db,
  entity: SyncEntityName,
  rows: Record<string, unknown>[],
): Promise<number> {
  if (!SYNC_ENTITIES.includes(entity)) {
    throw new Error(`Entity tidak dikenal: ${entity}`)
  }
  if (!rows.length) return 0

  const allowed = new Set(await tableColumns(db, entity))
  let applied = 0

  await db.transaction(async (tx) => {
    for (const row of rows) {
      const id = row.id as string | undefined
      if (!id) continue

      const localRows = await tx.query<{ updated_at: number; dirty: number }>(
        `SELECT updated_at, dirty FROM ${entity} WHERE id = ?`,
        [id],
      )
      const local = localRows[0]
      const incoming = Number(row.updated_at ?? 0)
      if (local) {
        if (local.dirty === 1) continue // perubahan lokal belum ke-push → menang
        if (incoming <= Number(local.updated_at ?? 0)) continue // stale
      }

      const clean: Record<string, unknown> = { dirty: 0 }
      for (const [k, v] of Object.entries(row)) {
        if (allowed.has(k)) clean[k] = v
      }
      if (entity === 'sales' && Object.hasOwn(clean, 'payment_allocations')) {
        // Confirm array shape first, then serialize it for SQLite TEXT storage.
        const normalized = salesPayloadForApi(clean) as Record<string, unknown>
        clean.payment_allocations = normalized.payment_allocations === null
          ? null : JSON.stringify(normalized.payment_allocations)
      }
      if (entity === 'sale_items' && Object.hasOwn(clean, 'modifiers_snapshot')) {
        // API transports a JSON array; SQLite's TEXT column stores its JSON text.
        clean.modifiers_snapshot = JSON.stringify(parseModifierSnapshot(clean.modifiers_snapshot))
      }
      const cols = Object.keys(clean)
      const placeholders = cols.map(() => '?').join(', ')
      const values = cols.map((c) => clean[c])
      await tx.run(
        `INSERT OR REPLACE INTO ${entity} (${cols.join(', ')}) VALUES (${placeholders})`,
        values,
      )
      applied++
    }
  })
  await persist()
  return applied
}
