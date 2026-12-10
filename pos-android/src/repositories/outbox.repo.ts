import type { Db, OutboxOp, OutboxRow, OutboxStatus } from '@/db/types'
import { persist } from '@/db/sqlite'
import { nowMs } from '@/lib/datetime'
import { uuid } from '@/lib/uuid'
import type { SyncEntityName } from '@/services/sync/applyPull'
import { assertPushResultMatchesSubmitted } from '@/services/sync/types'
import type { PushResult } from '@/services/sync/types'
import { currentSyncOriginStoreId } from '@/db/syncOrigin'

export interface FailedOutboxChange {
  id: string
  entity: string
  entityId: string
  lastError: string | null
  createdAt: number
}

interface PushFinalization {
  readonly rows: readonly OutboxRow[]
  readonly acked: PushResult['acked']
  readonly rejected: PushResult['rejected']
}

interface RecoverableDirtyRow extends Record<string, unknown> {
  id: string
  created_at: number
  deleted_at: number | null
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function payloadTimestamp(payload: unknown, key: 'updated_at' | 'deleted_at'): number {
  if (!isRecord(payload)) return 0
  const value = payload[key]
  return typeof value === 'number' ? value : 0
}

/** Akses ke change-log (outbox). Dipakai SyncEngine buat push perubahan. */
export class OutboxRepository {
  constructor(private readonly db: Db) {}

  async pending(limit = 200): Promise<OutboxRow[]> {
    return this.db.query<OutboxRow>(
      `SELECT * FROM outbox WHERE status = 'pending' ORDER BY created_at ASC, rowid ASC LIMIT ?`,
      [limit],
    )
  }

  async pendingForStore(storeId: string, limit = 200): Promise<OutboxRow[]> {
    return this.db.query<OutboxRow>(
      `SELECT * FROM outbox WHERE status = 'pending' AND source_store_id = ? ORDER BY created_at ASC, rowid ASC LIMIT ?`,
      [storeId, limit],
    )
  }

  async unresolvedSourceStoreIds(): Promise<Array<string | null>> {
    const rows = await this.db.query<{ source_store_id: string | null }>(
      `SELECT DISTINCT source_store_id FROM outbox WHERE status IN ('pending', 'failed')`,
    )
    return rows.map((row) => row.source_store_id ?? null)
  }

  async countPending(): Promise<number> {
    const rows = await this.db.query<{ n: number }>(
      `SELECT COUNT(*) as n FROM outbox WHERE status = 'pending'`,
    )
    return rows[0]?.n ?? 0
  }

  async countUnresolved(): Promise<number> {
    const rows = await this.db.query<{ readonly n: number }>(
      `SELECT COUNT(*) as n FROM outbox WHERE status IN ('pending', 'failed')`,
    )
    return rows[0]?.n ?? 0
  }

  async recoverMissingDirty(entities: readonly SyncEntityName[]): Promise<number> {
    let recovered = 0
    const sourceStoreId = await currentSyncOriginStoreId(this.db)

    await this.db.transaction(async (tx) => {
      for (const entity of entities) {
        const rows = await tx.query<RecoverableDirtyRow>(
          `SELECT row.*
           FROM ${entity} AS row
           WHERE row.dirty = 1
             AND NOT EXISTS (
               SELECT 1
               FROM outbox
               WHERE entity = ?
                 AND entity_id = row.id
             )
           ORDER BY row.created_at ASC, row.id ASC`,
          [entity],
        )

        for (const row of rows) {
          const op: OutboxOp = row.deleted_at === null ? 'update' : 'delete'
          const payload = op === 'delete' ? { id: row.id, deleted_at: row.deleted_at } : row
          await tx.run(
            `INSERT INTO outbox (id, entity, entity_id, op, payload, source_store_id, created_at, attempts, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, 'pending')`,
            [
              uuid(),
              entity,
              row.id,
              op,
              JSON.stringify(payload),
              sourceStoreId,
              nowMs(),
            ],
          )
          recovered += 1
        }
      }
    })

    if (recovered > 0) await persist()
    return recovered
  }

  async failed(limit = 3): Promise<FailedOutboxChange[]> {
    return this.db.query<FailedOutboxChange>(
      `SELECT
         id,
         entity,
         entity_id AS entityId,
         last_error AS lastError,
         created_at AS createdAt
       FROM outbox
       WHERE status = 'failed'
       ORDER BY created_at ASC
       LIMIT ?`,
      [limit],
    )
  }

  async retryFailed(): Promise<number> {
    let retried = 0

    await this.db.transaction(async (tx) => {
      const rows = await tx.query<OutboxRow>(
        `SELECT * FROM outbox WHERE status = 'failed' ORDER BY created_at ASC, rowid ASC`,
      )

      for (const row of rows) {
        const isLegacyCashflowPayload = row.entity === 'cashflow_entries'
          && row.last_error === 'invalid_payload'
          && row.op !== 'delete'

        if (isLegacyCashflowPayload) {
          const localRows = await tx.query<Record<string, unknown>>(
            'SELECT * FROM cashflow_entries WHERE id = ?',
            [row.entity_id],
          )
          const local = localRows[0]
          const localUpdatedAt = local?.updated_at
          const isValidLocalRow = !!local
            && local.id === row.entity_id
            && local.deleted_at == null
            && typeof localUpdatedAt === 'number'
            && Number.isSafeInteger(localUpdatedAt)
            && localUpdatedAt > 0

          if (!isValidLocalRow) continue

          const siblings = await tx.query<{ n: number }>(
            `SELECT COUNT(*) AS n FROM outbox
             WHERE entity = 'cashflow_entries' AND entity_id = ?
               AND status IN ('pending', 'failed') AND id != ?`,
            [row.entity_id, row.id],
          )
          if ((siblings[0]?.n ?? 0) > 0) continue

          // Manual retry rebuilds the rejected envelope from the one valid
          // persisted row. This repairs legacy wire representations even when
          // its timestamp is valid, without altering financial fields.
          const result = await tx.run(
            `UPDATE outbox SET payload = ?, status = 'pending', last_error = NULL
             WHERE id = ? AND status = 'failed'`,
            [JSON.stringify(local), row.id],
          )
          retried += result.changes
          continue
        }

        const result = await tx.run(
          `UPDATE outbox SET status = 'pending', last_error = NULL
           WHERE id = ? AND status = 'failed'`,
          [row.id],
        )
        retried += result.changes
      }
    })

    if (retried > 0) await persist()
    return retried
  }

  async finalizePush({ rows, acked, rejected }: PushFinalization): Promise<void> {
    const pushedById = new Map(rows.map((row) => [row.id, row]))
    assertPushResultMatchesSubmitted({ acked, rejected }, pushedById.keys())

    await this.db.transaction(async (tx) => {
      for (const id of acked) {
        const update = await tx.run(
          `UPDATE outbox
           SET status = 'sent', last_error = NULL, attempts = attempts + 1
           WHERE id = ? AND status = 'pending'`,
          [id],
        )
        const row = pushedById.get(id)
        if (update.changes === 1 && row) {
          await this.clearDirty(tx, row)
          await tx.run(`DELETE FROM outbox WHERE id = ? AND status = 'sent'`, [id])
        }
      }
      for (const rejectedChange of rejected) {
        await tx.run(
          `UPDATE outbox
           SET status = 'failed', last_error = ?, attempts = attempts + 1
           WHERE id = ? AND status = 'pending'`,
          [rejectedChange.reason, rejectedChange.id],
        )
      }
    })

    await persist()
  }

  async markStatus(id: string, status: OutboxStatus, error?: string): Promise<void> {
    await this.db.run(
      `UPDATE outbox SET status = ?, last_error = ?, attempts = attempts + 1 WHERE id = ?`,
      [status, error ?? null, id],
    )
  }

  /** Hapus baris yang sudah sukses ter-push (housekeeping). */
  async purgeSent(): Promise<void> {
    await this.db.run(`DELETE FROM outbox WHERE status = 'sent'`)
  }

  private async clearDirty(db: Db, row: OutboxRow): Promise<void> {
    const payload: unknown = JSON.parse(row.payload)
    if (row.op === 'delete') {
      await db.run(
        `UPDATE ${row.entity} SET dirty = 0 WHERE id = ? AND deleted_at = ?`,
        [row.entity_id, payloadTimestamp(payload, 'deleted_at')],
      )
      return
    }
    await db.run(
      `UPDATE ${row.entity} SET dirty = 0 WHERE id = ? AND updated_at = ?`,
      [row.entity_id, payloadTimestamp(payload, 'updated_at')],
    )
  }
}
