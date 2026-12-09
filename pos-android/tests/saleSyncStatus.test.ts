import assert from 'node:assert/strict'
import test from 'node:test'
import { isSaleSyncVerified, saleNeedsSync } from '../src/services/saleSyncStatus.ts'

test('a synced legacy sale with no local cashflow row is not falsely blocked from server Void preflight', () => {
  const status = { saleDirty: 0, saleOutboxCount: 0, relatedPendingCount: 0, checkError: '' }
  assert.equal(isSaleSyncVerified(status), true)
  assert.equal(saleNeedsSync(status), false)
})

test('Void waits while the sale, item, cashflow, or product still has unacknowledged changes', () => {
  for (const status of [
    { saleDirty: 1, saleOutboxCount: 0, relatedPendingCount: 0, checkError: '' },
    { saleDirty: 0, saleOutboxCount: 1, relatedPendingCount: 0, checkError: '' },
    { saleDirty: 0, saleOutboxCount: 0, relatedPendingCount: 1, checkError: '' },
  ]) {
    assert.equal(isSaleSyncVerified(status), false)
    assert.equal(saleNeedsSync(status), true)
  }
})

test('Void remains blocked when the local synchronization state cannot be read', () => {
  const status = { saleDirty: 0, saleOutboxCount: 1, relatedPendingCount: 1, checkError: 'DB error' }
  assert.equal(isSaleSyncVerified(status), false)
  assert.equal(saleNeedsSync(status), true)
})
