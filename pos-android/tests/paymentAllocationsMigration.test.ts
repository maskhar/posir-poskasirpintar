import assert from 'node:assert/strict'
import test from 'node:test'
import path from 'node:path'
import initSqlJs from 'sql.js'
import type { Db, RunResult } from '../src/db/types.ts'
import { runMigrations } from '../src/db/migrations.ts'

class SqlJsDb implements Db {
  private readonly raw: import('sql.js').Database
  readonly inTransaction: boolean
  constructor(raw: import('sql.js').Database, inTransaction = false) {
    this.raw = raw
    this.inTransaction = inTransaction
  }

  async query<T = Record<string, unknown>>(sql: string, params: unknown[] = []): Promise<T[]> {
    const statement = this.raw.prepare(sql)
    try {
      statement.bind(params as import('sql.js').SqlValue[])
      const rows: T[] = []
      while (statement.step()) rows.push(statement.getAsObject() as T)
      return rows
    } finally { statement.free() }
  }

  async run(sql: string, params: unknown[] = []): Promise<RunResult> {
    const statement = this.raw.prepare(sql)
    try {
      statement.bind(params as import('sql.js').SqlValue[])
      statement.step()
      return { changes: this.raw.getRowsModified() }
    } finally { statement.free() }
  }

  async execute(sql: string): Promise<void> { this.raw.exec(sql) }

  async transaction<T>(fn: (tx: Db) => Promise<T>): Promise<T> {
    if (this.inTransaction) return fn(this)
    this.raw.exec('BEGIN')
    try {
      const result = await fn(new SqlJsDb(this.raw, true))
      this.raw.exec('COMMIT')
      return result
    } catch (error) {
      this.raw.exec('ROLLBACK')
      throw error
    }
  }
}

test('v11 local sales survive v12 nullable allocation migration for upgrade recovery', async () => {
  const SQL = await initSqlJs({ locateFile: (file) => path.resolve('node_modules/sql.js/dist', file) })
  const raw = new SQL.Database()
  const db = new SqlJsDb(raw)
  raw.exec(`
    CREATE TABLE schema_migrations (version INTEGER PRIMARY KEY NOT NULL, name TEXT NOT NULL, applied_at INTEGER NOT NULL);
    INSERT INTO schema_migrations(version, name, applied_at)
    VALUES ${Array.from({ length: 11 }, (_, index) => `(${index + 1}, 'old', ${index + 1})`).join(',')};
    CREATE TABLE sales (
      id TEXT PRIMARY KEY, session_id TEXT, number TEXT NOT NULL, subtotal INTEGER NOT NULL DEFAULT 0,
      discount INTEGER NOT NULL DEFAULT 0, tax INTEGER NOT NULL DEFAULT 0, total INTEGER NOT NULL DEFAULT 0,
      paid INTEGER NOT NULL DEFAULT 0, change_due INTEGER NOT NULL DEFAULT 0, payment_method TEXT NOT NULL DEFAULT 'cash',
      status TEXT NOT NULL DEFAULT 'completed', open_bill_label TEXT, opened_at INTEGER, origin_device_id TEXT,
      sold_at INTEGER, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, deleted_at INTEGER,
      dirty INTEGER NOT NULL DEFAULT 1, sync_version INTEGER NOT NULL DEFAULT 0, remote_id TEXT,
      customer_name TEXT, void_reason TEXT, voided_at TEXT, void_approval_method TEXT,
      voided_by_name_snapshot TEXT, void_approver_name_snapshot TEXT,
      cash_returned_amount INTEGER NOT NULL DEFAULT 0
    );
    INSERT INTO sales (id, number, total, paid, payment_method, status, created_at, updated_at, dirty)
    VALUES ('legacy-sale', 'POS-1', 12000, 15000, 'cash', 'completed', 10, 20, 1);
  `)

  await runMigrations(db)
  const rows = await db.query<Record<string, unknown>>('SELECT * FROM sales WHERE id = ?', ['legacy-sale'])
  assert.equal(rows.length, 1)
  assert.equal(rows[0].total, 12000)
  assert.equal(rows[0].payment_allocations, null)
  const migration = await db.query<{ name: string }>('SELECT name FROM schema_migrations WHERE version = 12')
  assert.equal(migration[0]?.name, 'sale-payment-allocations')
  raw.close()
})
