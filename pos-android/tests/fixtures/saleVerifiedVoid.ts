import assert from 'node:assert/strict'
import { SaleRepository } from '../../src/repositories/sale.repo.ts'
import type { Db, Sale } from '../../src/db/types.ts'
import type { SaleVoidResponse } from '../../src/services/api/client.ts'

const verifiedVoid: SaleVoidResponse = {
  sale_id: 'sale-1', status: 'void', void: {
    id: 'void-1', reason: 'Pesanan salah', actor_name_snapshot: 'Ayu', approver_name_snapshot: 'Bimo',
    approval_method: 'owner_confirmation', voided_at: '2026-12-05T10:00:00.000Z', cash_returned_amount: 5000,
  },
}

const initialSale = {
  id: 'sale-1', created_at: 1, updated_at: 2, deleted_at: null, dirty: 0, sync_version: 7, remote_id: 'sale-1',
  session_id: 'session-1', number: 'T-1', subtotal: 5000, discount: 0, tax: 0, total: 5000, paid: 5000,
  change_due: 0, payment_method: 'cash', status: 'completed', open_bill_label: null, customer_name: null,
  void_reason: null, voided_at: null, void_approval_method: null, voided_by_name_snapshot: null,
  void_approver_name_snapshot: null, cash_returned_amount: 0, opened_at: null, origin_device_id: 'device-1', sold_at: 3,
} as Sale

class SaleDb implements Db {
  row = { ...initialSale }
  pendingOutbox = 0
  updates = 0
  inTransaction = false
  async query<T>(sql: string): Promise<T[]> {
    if (sql.includes('COUNT(*) AS n FROM outbox')) return [{ n: this.pendingOutbox } as T]
    if (sql.includes('FROM sales WHERE id = ?')) return this.row.deleted_at === null ? [this.row as T] : []
    throw new Error(`Unexpected query: ${sql}`)
  }
  async run(sql: string, params: unknown[] = []) {
    if (!sql.startsWith('UPDATE sales SET status =')) throw new Error(`Unexpected write: ${sql}`)
    this.updates++
    const [reason, voidedAt, method, actor, approver, cashReturned, updatedAt] = params as [string, string, Sale['void_approval_method'], string, string, number, number]
    this.row = { ...this.row, status: 'void', void_reason: reason, voided_at: voidedAt, void_approval_method: method,
      voided_by_name_snapshot: actor, void_approver_name_snapshot: approver, cash_returned_amount: cashReturned,
      updated_at: Math.max(this.row.updated_at, updatedAt), dirty: 0 }
    return { changes: 1 }
  }
  async execute() {}
  async transaction<T>(fn: (tx: Db) => Promise<T>): Promise<T> { return fn(this) }
}

const db = new SaleDb()
const repo = new SaleRepository(db)
const first = await repo.applyVerifiedVoid(verifiedVoid)
const second = await repo.applyVerifiedVoid(verifiedVoid)
assert.equal(first.status, 'void')
assert.equal(first.dirty, 0)
assert.equal(first.sync_version, 7)
assert.equal(first.remote_id, 'sale-1')
assert.equal(second.status, 'void')
assert.equal(db.updates, 1)
const pendingDb = new SaleDb()
pendingDb.pendingOutbox = 1
await assert.rejects(new SaleRepository(pendingDb).applyVerifiedVoid(verifiedVoid), /belum di-ACK/)
assert.equal(pendingDb.updates, 0)
const divergentDb = new SaleDb()
divergentDb.row = { ...divergentDb.row, status: 'void', void_reason: 'Audit berbeda' }
await assert.rejects(new SaleRepository(divergentDb).applyVerifiedVoid(verifiedVoid), /berbeda dengan respons server/)
assert.equal(divergentDb.updates, 0)
console.log('void-persistence-ok')
