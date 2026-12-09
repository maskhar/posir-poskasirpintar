import assert from 'node:assert/strict'
import test from 'node:test'
import { classifyAccountRecovery } from '../src/services/auth/onboardingAccess.ts'

const base = {
  sourceStoreId: 'store-1',
  sourceUserId: 'user-1',
  nextStoreId: 'store-1',
  nextUserId: 'user-1',
  nextRole: 'owner',
  restrictedDeviceMode: false,
  hasLocalData: true,
  hasUnresolvedOutbox: false,
  hasPaymentEvidenceQueue: false,
  hasSyncedBefore: false,
}

test('missing token alone does not block same account and same store recovery', () => {
  // Token is deliberately not part of the recovery identity contract: after
  // upgrade, persisted local identity/outbox can remain while auth is absent.
  assert.equal(classifyAccountRecovery(base), null)
  assert.equal(classifyAccountRecovery({ ...base, hasUnresolvedOutbox: true }), null)
  assert.equal(classifyAccountRecovery({ ...base, hasPaymentEvidenceQueue: true }), null)
})

test('different account cannot inherit unresolved changes from same store', () => {
  assert.equal(classifyAccountRecovery({
    ...base,
    nextUserId: 'user-2',
    hasUnresolvedOutbox: true,
  }), 'different_account')
})

test('different store cannot inherit unresolved changes from old store', () => {
  assert.equal(classifyAccountRecovery({
    ...base,
    nextStoreId: 'store-2',
    hasPaymentEvidenceQueue: true,
  }), 'different_account')
})

test('same cashier account can recover as owner on same store with unsynced changes', () => {
  assert.equal(classifyAccountRecovery({
    ...base,
    restrictedDeviceMode: true,
    nextRole: 'owner',
    hasUnresolvedOutbox: true,
  }), null)
})

test('different owner cannot inherit cashier changes on same store', () => {
  assert.equal(classifyAccountRecovery({
    ...base,
    restrictedDeviceMode: true,
    nextUserId: 'owner-2',
    nextRole: 'owner',
    hasUnresolvedOutbox: true,
  }), 'different_account')
})

test('stale local store with an account that has no available store is identified', () => {
  assert.equal(classifyAccountRecovery({ ...base, nextStoreId: null }), 'store_unavailable')
  assert.equal(classifyAccountRecovery({ ...base, nextStoreId: null, hasLocalData: false }), null)
})

test('owner can first attach local data; cashier cannot claim owner-owned local catalog', () => {
  const firstAttachment = {
    ...base,
    sourceStoreId: null,
    sourceUserId: 'user-1',
    nextStoreId: 'store-1',
    hasUnresolvedOutbox: true,
  }

  assert.equal(classifyAccountRecovery(firstAttachment), null)
  assert.equal(classifyAccountRecovery({ ...firstAttachment, nextRole: 'cashier' }), 'owner_required')
})

test('failed outbox is treated as unresolved when account identity changes', () => {
  assert.equal(classifyAccountRecovery({
    ...base,
    nextUserId: 'user-2',
    hasUnresolvedOutbox: true,
  }), 'different_account')
})

test('legacy local data without recorded owner/store cannot silently attach to a new owner', () => {
  assert.equal(classifyAccountRecovery({
    ...base,
    sourceStoreId: null,
    sourceUserId: null,
    hasSyncedBefore: true,
    hasUnresolvedOutbox: true,
  }), 'unknown_source')
  assert.equal(classifyAccountRecovery({
    ...base,
    sourceStoreId: null,
    sourceUserId: null,
    hasSyncedBefore: false,
    hasLocalData: true,
  }), 'unknown_source')
  assert.equal(classifyAccountRecovery({
    ...base,
    sourceStoreId: null,
    sourceUserId: 'user-1',
    hasSyncedBefore: true,
    hasLocalData: true,
  }), 'unknown_source')
})
