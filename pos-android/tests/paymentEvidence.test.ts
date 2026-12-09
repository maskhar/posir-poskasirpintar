import assert from 'node:assert/strict'
import test from 'node:test'
import type { Db, PaymentEvidenceQueueRow } from '../src/db/types.ts'
import type { EvidenceApi } from '../src/services/paymentEvidence.service.ts'
import { createPaymentEvidence, processPaymentEvidenceQueue } from '../src/services/paymentEvidence.service.ts'

class EvidenceDb implements Db {
  queue: PaymentEvidenceQueueRow[] = []
  sale = { total: 50_000, paid: 50_000, change_due: 0, payment_method: 'qris', payment_allocations: null as string | null, status: 'completed', origin_device_id: 'device-a', dirty: 0, deleted_at: null }
  pendingOutbox: Array<{ entity: string }> = []
  cashflow = [{ id: 'cashflow-1' }]
  persisted = 0
  get inTransaction() { return false }
  async query<T>(sql: string, params: unknown[] = []): Promise<T[]> {
    if (sql.includes('SELECT total, payment_method, payment_allocations, paid, change_due, status, origin_device_id')) return [this.sale as T]
    if (sql.includes('SELECT id, sale_id, status FROM payment_evidence_queue')) return this.queue.filter((row) => row.sale_id === params[0]).map(({ id, sale_id, status }) => ({ id, sale_id, status }) as T)
    if (sql.includes("WHERE status = 'pending' ORDER BY created_at")) return this.queue.filter((row) => row.status === 'pending') as T[]
    if (sql.includes('SELECT total, payment_method, payment_allocations, paid, change_due, dirty, deleted_at, status FROM sales')) return [this.sale as T]
    if (sql.includes('SELECT entity FROM outbox')) return this.pendingOutbox as T[]
    if (sql.includes("FROM cashflow_entries WHERE source = 'sale'")) return this.cashflow as T[]
    throw new Error(`Unhandled query: ${sql}`)
  }
  async run(sql: string, params: unknown[] = []) {
    if (sql.includes('INSERT INTO payment_evidence_queue')) {
      const [id, sale_id, payment_method, amount, merchant_reference, mime, photo, store_id, device_id, , created_at] = params
      this.queue.push({ id, sale_id, payment_method, amount, merchant_reference, mime, photo, store_id, device_id, status: 'pending', created_at } as PaymentEvidenceQueueRow)
      return { changes: 1 }
    }
    if (sql.includes("UPDATE payment_evidence_queue SET status = 'uploaded'")) {
      const row = this.queue.find((item) => item.id === params[2])
      if (!row || row.status !== 'pending') return { changes: 0 }
      row.status = 'uploaded'
      row.evidence_id = String(params[0])
      row.server_status = String(params[1])
      return { changes: 1 }
    }
    throw new Error(`Unhandled run: ${sql}`)
  }
  async execute() {}
  async transaction<T>(fn: (tx: Db) => Promise<T>): Promise<T> { return fn(this) }
}

const photo = () => new Blob([new Uint8Array([1, 2, 3, 4])], { type: 'image/jpeg' })
const input = () => ({ saleId: 'sale-1', paymentMethod: 'qris' as const, amount: 50_000, photo: photo(), storeId: 'store-1', deviceId: 'device-a', merchantReference: 'R-1' })
const response = () => ({ id: 'evidence-1', sale_id: 'sale-1', status: 'pending', payment_method: 'qris', amount: 50_000, merchant_reference: 'R-1' as string | null, created_at: new Date().toISOString() })

function fakeApi(status: number, db: EvidenceDb): EvidenceApi {
  return {
    async uploadPaymentEvidence(_saleId: string, fields) {
      assert.equal(fields.idempotencyKey, db.queue[0]?.id)
      assert.equal(fields.photo.size, 4)
      if (status === 409) throw Object.assign(new Error('Idempotency conflict'), { status: 409 })
      return { ...response(), merchant_reference: response().merchant_reference ?? null }
    },
  }
}

test('rejects image type, file size, amount and method mismatch', async () => {
  const db = new EvidenceDb()
  await assert.rejects(() => createPaymentEvidence({ ...input(), photo: new Blob(['x'], { type: 'image/gif' }) }, db, async () => {}), /JPEG, PNG, or WebP/)
  await assert.rejects(() => createPaymentEvidence({ ...input(), photo: new Blob([new Uint8Array(4 * 1024 * 1024 + 1)], { type: 'image/jpeg' }) }, db, async () => {}), /4 MiB/)
  await assert.rejects(() => createPaymentEvidence({ ...input(), amount: 49_999 }, db, async () => {}), /equal sale total/)
  await assert.rejects(() => createPaymentEvidence({ ...input(), paymentMethod: 'transfer' }, db, async () => {}), /match sale payment method/)
  assert.equal(db.queue.length, 0)
})

test('evidence waits for completed sale and matching cashflow ACK', async () => {
  const db = new EvidenceDb()
  const queued = await createPaymentEvidence(input(), db, async () => { db.persisted++ })
  assert.equal(queued.status, 'pending')
  assert.equal(db.persisted, 1)
  db.sale.dirty = 1
  let calls = 0
  const deferred = await processPaymentEvidenceQueue({ async uploadPaymentEvidence() { calls++; return response() } }, db, async () => {})
  assert.equal(deferred.deferred, 1)
  assert.equal(calls, 0)
  assert.equal(db.queue[0].status, 'pending')
  assert.equal(db.queue[0].id, queued.idempotencyKey)
})

test('201 and identical retry 200 mark uploaded only after matching response', async () => {
  for (const status of [201, 200]) {
    const db = new EvidenceDb()
    await createPaymentEvidence(input(), db, async () => {})
    const result = await processPaymentEvidenceQueue(fakeApi(status, db), db, async () => {})
    assert.equal(result.uploaded, 1, JSON.stringify({ ...result, queue: db.queue }))
    assert.equal(db.queue[0].status, 'uploaded')
    assert.equal(db.queue[0].evidence_id, 'evidence-1')
  }
})

test('409 preserves local photo, pending status and same idempotency key', async () => {
  const db = new EvidenceDb()
  const queued = await createPaymentEvidence(input(), db, async () => {})
  const originalPhoto = db.queue[0].photo
  const result = await processPaymentEvidenceQueue(fakeApi(409, db), db, async () => {})
  assert.equal(result.errors[0].status, 409)
  assert.equal(db.queue[0].status, 'pending')
  assert.equal(db.queue[0].photo, originalPhoto)
  assert.equal(db.queue[0].id, queued.idempotencyKey)
})

test('split evidence binds one non-cash tender amount, not full transaction', async () => {
  const db = new EvidenceDb()
  db.sale = { ...db.sale, total: 15_000, paid: 15_000, payment_method: 'mixed', payment_allocations: JSON.stringify([
    { method: 'cash', amount: 8000 }, { method: 'qris', amount: 7000 },
  ]) }
  await assert.rejects(() => createPaymentEvidence({ ...input(), amount: 15_000 }, db, async () => {}), /equal sale total/)
  const queued = await createPaymentEvidence({ ...input(), amount: 7000 }, db, async () => {})
  assert.equal(queued.status, 'pending')
  const api: EvidenceApi = {
    async uploadPaymentEvidence(_saleId, fields) {
      assert.equal(fields.paymentMethod, 'qris')
      assert.equal(fields.amount, 7000)
      return { ...response(), amount: 7000 }
    },
  }
  const done = await processPaymentEvidenceQueue(api, db, async () => {})
  assert.equal(done.uploaded, 1)
})
