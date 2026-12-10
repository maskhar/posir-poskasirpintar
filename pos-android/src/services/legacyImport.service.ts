import { v5 as uuidv5 } from 'uuid'
import { Directory, Encoding, Filesystem } from '@capacitor/filesystem'
import { getDb, persist } from '@/db/sqlite'
import { SYNC_ENTITIES } from '@/services/sync/applyPull'

/** Retain eight-entity compatibility when no modifier data exists. */
export const LEGACY_SYNC_ENTITIES = SYNC_ENTITIES.filter((entity) => ![
  'modifier_groups', 'modifier_options', 'product_modifier_groups',
].includes(entity))
export type LegacySyncEntityName = (typeof LEGACY_SYNC_ENTITIES)[number]
export type SnapshotEntityName = (typeof SYNC_ENTITIES)[number]
import type { ChangeEnvelope } from '@/services/sync/types'
import type { LegacyImportManifest } from '@/services/api/client'
import type { Db } from '@/db/types'
import { salesPayloadForApi } from '@/services/paymentAllocations'

const LEGACY_NAMESPACE = 'c8b9d2ea-3de9-4df9-8bbd-45f040e75d5e'
const MAX_BATCH_SIZE = 200

export interface LegacySnapshotRow {
  readonly entity: SnapshotEntityName
  readonly entityId: string
  readonly updatedAt: number
  readonly envelope: ChangeEnvelope
}

export interface LegacySnapshotBatch {
  readonly index: number
  readonly changes: ChangeEnvelope[]
  readonly rows: LegacySnapshotRow[]
  readonly manifest: LegacyImportManifest
}

export interface LegacySnapshot {
  readonly id: string
  readonly counts: Record<SnapshotEntityName, number>
  readonly total: number
  readonly evidenceCount: number
  readonly unsupportedCount: number
  readonly hadPreviousSync: boolean
  readonly batches: LegacySnapshotBatch[]
}

function entityCounts(entities: readonly SnapshotEntityName[]): Record<SnapshotEntityName, number> {
  return Object.fromEntries(entities.map((entity) => [entity, 0])) as Record<SnapshotEntityName, number>
}

function safeInt(value: unknown): number {
  const number = Number(value)
  return Number.isSafeInteger(number) && number >= 0 ? number : 0
}

async function stableFingerprint(value: string): Promise<string> {
  // One algorithm on every Android WebView and web context; retry IDs must
  // never change when SubtleCrypto availability changes across app updates.
  return uuidv5(value, LEGACY_NAMESPACE)
}

/** Build an immutable, repeatable full snapshot; never derives import from only dirty/outbox rows. */
export async function buildLegacySnapshot(input: {
  deviceId: string
  sourceUserId: string | null
  sourceStoreId: string | null
  db?: Db
}): Promise<LegacySnapshot> {
  const db = input.db ?? getDb()
  const rows: LegacySnapshotRow[] = []
  const allCounts = entityCounts(SYNC_ENTITIES)
  let hasModifierRows = false
  const identityParts = [input.deviceId, input.sourceUserId ?? 'unknown-user', input.sourceStoreId ?? 'unknown-store']

  for (const entity of SYNC_ENTITIES) {
    const tableRows = await db.query<Record<string, unknown>>(
      `SELECT * FROM ${entity} ORDER BY created_at ASC, id ASC`,
    )
    allCounts[entity] = tableRows.length
    if (['modifier_groups', 'modifier_options', 'product_modifier_groups'].includes(entity) && tableRows.length > 0) hasModifierRows = true
    for (const row of tableRows) {
      if (typeof row.id !== 'string' || !row.id) {
        throw new Error(`Baris ${entity} tanpa ID valid tidak dapat diimpor; data lokal tetap disimpan.`)
      }
      const updatedAt = safeInt(row.updated_at)
      const payload: Record<string, unknown> = entity === 'sales'
        ? salesPayloadForApi({ ...row, dirty: 0 }) as Record<string, unknown>
        : { ...row, dirty: 0 }
      if (entity === 'media' && row.deleted_at != null) {
        payload.data = null
        payload.remote_url = null
      }
      identityParts.push(`${entity}:${row.id}:${updatedAt}:${await stableFingerprint(JSON.stringify(payload))}`)
      rows.push({
        entity,
        entityId: row.id,
        updatedAt,
        envelope: {
          id: '',
          entity,
          entityId: row.id,
          ...(input.sourceStoreId ? { sourceStoreId: input.sourceStoreId } : {}),
          op: 'insert',
          // `dirty` is local queue state and changes after each ACK; normalize
          // it so a resumed import uses the identical payload/hash.
          payload,
          createdAt: safeInt(row.created_at),
        },
      })
    }
  }

  const snapshotEntities: SnapshotEntityName[] = hasModifierRows ? [...SYNC_ENTITIES] : [...LEGACY_SYNC_ENTITIES]
  const counts = Object.fromEntries(snapshotEntities.map((entity) => [entity, allCounts[entity]])) as Record<SnapshotEntityName, number>

  const unknownOutbox = await db.query<{ count: number }>(
    `SELECT COUNT(*) AS count FROM outbox WHERE entity NOT IN (${snapshotEntities.map(() => '?').join(', ')})`,
    [...snapshotEntities],
  )
  // A queued mutation without a live source row cannot be represented by a
  // full insert snapshot. Never unlock ordinary sync and leak that old outbox
  // into the newly selected tenant after a partial import.
  const snapshotRowKeys = new Set(rows.map((row) => `${row.entity}:${row.entityId}`))
  const outboxRows = await db.query<{ entity: string; entity_id: string }>('SELECT entity, entity_id FROM outbox')
  const orphanOutboxCount = outboxRows.filter((row) => snapshotEntities.includes(row.entity as SnapshotEntityName)
    && !snapshotRowKeys.has(`${row.entity}:${row.entity_id}`)).length
  const missingMedia = await db.query<{ count: number }>(
    "SELECT COUNT(*) AS count FROM media WHERE deleted_at IS NULL AND (data IS NULL OR TRIM(data) = '')",
  )
  const evidence = await db.query<{ count: number }>('SELECT COUNT(*) AS count FROM payment_evidence_queue')
  const syncRows = await db.query<{ count: number }>('SELECT COUNT(*) AS count FROM sync_state')
  const snapshotId = uuidv5(identityParts.join('|'), LEGACY_NAMESPACE)
  for (const row of rows) {
    row.envelope.id = uuidv5(`${snapshotId}:${row.entity}:${row.entityId}:${row.updatedAt}`, LEGACY_NAMESPACE)
  }

  const batches: LegacySnapshotBatch[] = []
  const batchCount = Math.max(1, Math.ceil(rows.length / MAX_BATCH_SIZE))
  for (let index = 0; index < batchCount; index += 1) {
    const batchRows = rows.slice(index * MAX_BATCH_SIZE, (index + 1) * MAX_BATCH_SIZE)
    const batchEntities = entityCounts(snapshotEntities)
    for (const row of batchRows) batchEntities[row.entity] += 1
    const manifest: LegacyImportManifest = {
      snapshot_id: snapshotId,
      batch_index: index,
      batch_count: batchCount,
      snapshot_entities: counts,
      batch_entities: batchEntities,
      payment_evidence_count: safeInt(evidence[0]?.count),
      unsupported_count: safeInt(unknownOutbox[0]?.count)
        + orphanOutboxCount
        + safeInt(missingMedia[0]?.count),
    }
    batches.push({ index, rows: batchRows, changes: batchRows.map((row) => row.envelope), manifest })
  }

  return {
    id: snapshotId,
    counts,
    total: rows.length,
    evidenceCount: safeInt(evidence[0]?.count),
    unsupportedCount: batches[0]?.manifest.unsupported_count ?? 0,
    hadPreviousSync: safeInt(syncRows[0]?.count) > 0,
    batches,
  }
}

/** Remove stale outbox rows only after server ACK and only if row stayed unchanged since snapshot. */
export async function acknowledgeLegacyImport(
  batch: LegacySnapshotBatch,
  acked: readonly string[],
  db: Db = getDb(),
): Promise<void> {
  const ackSet = new Set(acked)
  await db.transaction(async (tx) => {
    for (const row of batch.rows) {
      if (!ackSet.has(row.envelope.id)) continue
      const table = row.entity
      await tx.run(`UPDATE ${table} SET dirty = 0 WHERE id = ? AND updated_at = ?`, [row.entityId, row.updatedAt])
      const stillCurrent = await tx.query<{ id: string }>(
        `SELECT id FROM ${table} WHERE id = ? AND updated_at = ?`,
        [row.entityId, row.updatedAt],
      )
      if (stillCurrent.length) {
        await tx.run('DELETE FROM outbox WHERE entity = ? AND entity_id = ?', [table, row.entityId])
      }
    }
  })
  await persist()
}

/** Private device backup: business rows, outbox, evidence photos and source metadata; never a share-sheet plaintext export. */
export async function saveLegacyBackup(snapshot: LegacySnapshot): Promise<string> {
  const path = `legacy-backups/backup-${snapshot.id}.json`
  try {
    await Filesystem.stat({ path, directory: Directory.Data })
    return path
  } catch {
    // No backup for this immutable snapshot yet.
  }
  const db = getDb()
  const tables = [...SYNC_ENTITIES, 'outbox', 'payment_evidence_queue', 'sync_state', 'schema_migrations'] as const
  const records: Record<string, Record<string, unknown>[]> = {}
  await db.transaction(async (tx) => {
    for (const table of tables) records[table] = await tx.query<Record<string, unknown>>(`SELECT * FROM ${table}`)
    records.settings = await tx.query<Record<string, unknown>>(
      "SELECT * FROM settings WHERE key IN ('account_previous_store_id', 'account_previous_user_id', 'account_store_id', 'account_recovery_reason', 'account_store_selection_required', 'device_id')",
    )
  })
  await Filesystem.mkdir({ path: 'legacy-backups', directory: Directory.Data, recursive: true })
  await Filesystem.writeFile({
    path,
    directory: Directory.Data,
    encoding: Encoding.UTF8,
    data: JSON.stringify({ format: 'carubra-local-business-backup-v1', snapshotId: snapshot.id, createdAt: Date.now(), tables: records }),
  })
  return path
}
