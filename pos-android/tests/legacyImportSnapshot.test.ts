import assert from 'node:assert/strict'
import test from 'node:test'
import { acknowledgeLegacyImport, buildLegacySnapshot } from '../src/services/legacyImport.service.ts'

const entities = ['categories', 'products', 'media', 'cashier_sessions', 'sales', 'sale_items', 'cashflow_categories', 'cashflow_entries'] as const

function fakeDb(input: { mediaData?: string | null; evidence?: number; tombstoned?: boolean; orphanOutbox?: boolean; modifier?: boolean; modifierOnly?: boolean } = {}) {
  return {
    async query(sql: string) {
      if (sql.startsWith('SELECT * FROM')) {
        const entity = sql.match(/FROM ([a-z_]+)/)?.[1] ?? ''
        if (entity === 'media') return input.modifierOnly ? [] : [{ id: 'media-1', created_at: 1, updated_at: 2, deleted_at: null, dirty: 1, data: input.mediaData ?? 'YQ==', remote_url: null }]
        if (entity === 'sales') return input.modifierOnly ? [] : [{ id: 'sale-1', created_at: 1, updated_at: 2, deleted_at: input.tombstoned ? 2 : null, dirty: 1, total: 500 }]
        if (entity === 'modifier_groups' && input.modifier) return [{ id: 'g1', created_at: 1, updated_at: 2, deleted_at: null, dirty: 1, name: 'Level', active: 1 }]
        return []
      }
      if (sql === 'SELECT entity, entity_id FROM outbox') return input.orphanOutbox ? [{ entity: 'sales', entity_id: 'deleted-sale' }] : []
      if (sql.includes('FROM outbox')) return [{ count: 0 }]
      if (sql.includes('FROM modifier_groups')) return [{ count: input.modifier ? 1 : 0 }]
      if (sql.includes('FROM media')) return [{ count: input.mediaData === null ? 1 : 0 }]
      if (sql.includes('payment_evidence_queue')) return [{ count: input.evidence ?? 0 }]
      if (sql.includes('sync_state')) return [{ count: 0 }]
      return []
    },
  }
}

test('snapshot manifest matches Laravel legacy validator: exact 8 entities and <=200 rows per batch', async () => {
  const db = fakeDb()
  const snapshot = await buildLegacySnapshot({ deviceId: 'device-1', sourceUserId: '1', sourceStoreId: '5', db: db as never })
  assert.equal(snapshot.total, 2)
  assert.deepEqual(Object.keys(snapshot.counts), entities)
  assert.equal(snapshot.batches.length, 1)
  assert.equal(snapshot.batches[0]?.manifest.batch_count, 1)
  assert.equal(snapshot.batches[0]?.manifest.batch_index, 0)
  assert.deepEqual(Object.keys(snapshot.batches[0]?.manifest.snapshot_entities ?? {}), entities)
  assert.deepEqual(snapshot.batches[0]?.manifest.batch_entities, { categories: 0, products: 0, media: 1, cashier_sessions: 0, sales: 1, sale_items: 0, cashflow_categories: 0, cashflow_entries: 0 })
  assert.equal(snapshot.batches[0]?.changes[0]?.op, 'insert')
  assert.equal(snapshot.batches[0]?.changes[0]?.payload.dirty, 0)
  assert.equal(snapshot.batches[0]?.changes[0]?.payload.data, 'YQ==')
  const repeated = await buildLegacySnapshot({ deviceId: 'device-1', sourceUserId: '1', sourceStoreId: '5', db: fakeDb() as never })
  assert.equal(snapshot.id, repeated.id)
  assert.deepEqual(snapshot.batches[0]?.changes.map((change) => change.id), repeated.batches[0]?.changes.map((change) => change.id))
  assert.deepEqual(snapshot.batches[0]?.changes.map((change) => change.payload), repeated.batches[0]?.changes.map((change) => change.payload))
  assert.deepEqual(snapshot.batches[0]?.manifest, repeated.batches[0]?.manifest)
})

test('snapshot halts for queued evidence and missing media bytes before upload', async () => {
  const queued = await buildLegacySnapshot({ deviceId: 'd', sourceUserId: null, sourceStoreId: null, db: fakeDb({ evidence: 1 }) as never })
  assert.equal(queued.evidenceCount, 1)
  const missing = await buildLegacySnapshot({ deviceId: 'd', sourceUserId: null, sourceStoreId: null, db: fakeDb({ mediaData: null }) as never })
  assert.equal(missing.unsupportedCount, 1)
  const orphan = await buildLegacySnapshot({ deviceId: 'd', sourceUserId: null, sourceStoreId: null, db: fakeDb({ orphanOutbox: true }) as never })
  assert.equal(orphan.unsupportedCount, 1)
})

test('legacy tombstone remains an insert snapshot row, not an unsupported delete op', async () => {
  const snapshot = await buildLegacySnapshot({ deviceId: 'd', sourceUserId: '1', sourceStoreId: '5', db: fakeDb({ tombstoned: true }) as never })
  assert.equal(snapshot.unsupportedCount, 0)
  assert.equal(snapshot.counts.sales, 1)
  const sale = snapshot.batches[0]?.changes.find((change) => change.entity === 'sales')
  assert.equal(sale?.op, 'insert')
  assert.equal(sale?.payload.deleted_at, 2)
})

test('new APK with modifiers uses complete 11-entity manifest; legacy without modifiers remains 8', async () => {
  const snapshot = await buildLegacySnapshot({ deviceId: 'd', sourceUserId: '1', sourceStoreId: '5', db: fakeDb({ modifier: true }) as never })
  assert.equal(Object.keys(snapshot.counts).length, 11)
  assert.equal(snapshot.counts.modifier_groups, 1)
  assert.equal(snapshot.total, 3)
  assert.equal(snapshot.unsupportedCount, 0)
  assert.equal(snapshot.batches[0]?.changes.find((change) => change.entity === 'modifier_groups')?.payload.name, 'Level')
})

test('modifier-only local data remains eligible for explicit recovery', async () => {
  const snapshot = await buildLegacySnapshot({ deviceId: 'd', sourceUserId: '1', sourceStoreId: '5', db: fakeDb({ modifier: true, modifierOnly: true }) as never })
  assert.equal(snapshot.total, 1)
  assert.equal(snapshot.counts.modifier_groups, 1)
  assert.equal(snapshot.unsupportedCount, 0)
  assert.equal(snapshot.batches[0]?.manifest.batch_entities.modifier_groups, 1)
})

test('ACK clears tombstone outbox only when source row still matches snapshot timestamp', async () => {
  const snapshot = await buildLegacySnapshot({ deviceId: 'd', sourceUserId: '1', sourceStoreId: '5', db: fakeDb({ tombstoned: true }) as never })
  const batch = snapshot.batches[0]!
  const saleEnvelope = batch.changes.find((change) => change.entity === 'sales')!
  const calls: string[] = []
  const ackDb = {
    async transaction(fn: (db: unknown) => Promise<void>) { return fn(this) },
    async run(sql: string) { calls.push(sql); return { changes: 1 } },
    async query(sql: string) {
      calls.push(sql)
      if (sql.includes('SELECT id FROM sales')) return [{ id: 'sale-1' }]
      return []
    },
  }
  await acknowledgeLegacyImport(batch, [saleEnvelope.id], ackDb as never)
  const tombstoneCheck = calls.find((sql) => sql.includes('SELECT id FROM sales'))
  assert.ok(tombstoneCheck)
  assert.doesNotMatch(tombstoneCheck!, /deleted_at\s+IS\s+NULL/)
  assert.ok(calls.some((sql) => sql.includes('DELETE FROM outbox')))
})

