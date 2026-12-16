import assert from 'node:assert/strict'
import test from 'node:test'
import { cashierAllowedPath, classifyAccountRecovery, employeeAllowedPath, isFirstCloudAttachment, mayClearKnownStoreCache, onboardingRedirect, roleAccessRedirect, shouldRedirectToLocalLock, shouldResumeSourceOutlet, unlinkedAccountSwitchHasForeignData } from '../src/services/auth/onboardingAccess.ts'

const base = { path: '/pos', authenticated: false, pending: false, restrictedDeviceMode: false, online: true }

test('fresh guest is redirected to auth before accessing POS', () => {
  assert.equal(onboardingRedirect(base), '/connect')
  assert.equal(onboardingRedirect({ ...base, path: '/connect' }), null)
})

test('pending owner is routed to onboarding and can logout through connect', () => {
  assert.equal(onboardingRedirect({ ...base, authenticated: true, pending: true }), '/onboarding')
  assert.equal(onboardingRedirect({ ...base, path: '/connect', authenticated: true, pending: true }), null)
  assert.equal(onboardingRedirect({ ...base, path: '/onboarding', authenticated: true, pending: true }), null)
  assert.equal(onboardingRedirect({ ...base, path: '/lock', authenticated: true, pending: true }), '/onboarding')
})

test('recovery-only login cannot reach POS, onboarding or local PIN lock', () => {
  for (const path of ['/pos', '/onboarding', '/lock']) {
    assert.equal(onboardingRedirect({ ...base, path, authenticated: true, recoveryRequired: true }), '/connect')
  }
  assert.equal(onboardingRedirect({ ...base, path: '/connect', authenticated: true, recoveryRequired: true }), null)
})

test('pending Owner may finish shop onboarding while legacy data remains quarantined', () => {
  assert.equal(onboardingRedirect({ ...base, path: '/onboarding', authenticated: true, pending: true, recoveryRequired: true }), null)
  assert.equal(onboardingRedirect({ ...base, path: '/pos', authenticated: true, pending: true, recoveryRequired: true }), '/connect')
})

test('Owner confirms shop even with one store; cashier-only account enters assigned shop directly', () => {
  assert.equal(onboardingRedirect({ ...base, authenticated: true, storeSelectionRequired: true }), '/stores/select')
  assert.equal(onboardingRedirect({ ...base, authenticated: true, storeSelectionRequired: true, path: '/stores/select' }), null)
  assert.equal(onboardingRedirect({ ...base, authenticated: true, storeSelectionRequired: true, path: '/connect' }), null)
  assert.equal(onboardingRedirect({ ...base, authenticated: true, path: '/stores/select' }), '/')
  assert.equal(shouldRedirectToLocalLock({ locked: true, path: '/stores/select', authenticated: true, pending: false, storeSelectionRequired: true }), false)
})

test('completed account and legacy completed account can continue to POS', () => {
  assert.equal(onboardingRedirect({ ...base, authenticated: true }), null)
  assert.equal(onboardingRedirect({ ...base, path: '/onboarding', authenticated: true }), '/')
})

test('cashier offline lease remains usable offline and reconnects when online', () => {
  assert.equal(onboardingRedirect({ ...base, restrictedDeviceMode: true, online: false }), null)
  assert.equal(onboardingRedirect({ ...base, restrictedDeviceMode: true, online: true }), '/connect')
})

test('cashier PIN lock route is allowed without redirect loop, but not for guest or pending owner', () => {
  assert.equal(cashierAllowedPath('/lock'), true)
  assert.equal(shouldRedirectToLocalLock({ locked: true, path: '/pos', authenticated: true, pending: false }), true)
  assert.equal(shouldRedirectToLocalLock({ locked: true, path: '/lock', authenticated: true, pending: false }), false)
  assert.equal(onboardingRedirect({ ...base, path: '/lock', restrictedDeviceMode: true, online: false }), null)
  assert.equal(shouldRedirectToLocalLock({ locked: true, path: '/onboarding', authenticated: false, pending: false }), false)
  assert.equal(onboardingRedirect({ ...base, path: '/lock' }), '/connect')
})

test('employee can access attendance and account only; cashier attendance remains allowed', () => {
  assert.equal(employeeAllowedPath('/attendance'), true)
  assert.equal(employeeAllowedPath('/attendance/account'), true)
  assert.equal(employeeAllowedPath('/connect'), true)
  assert.equal(employeeAllowedPath('/lock'), true)
  for (const path of ['/pos', '/transactions', '/cashier', '/printer', '/settings', '/stores/select']) {
    assert.equal(employeeAllowedPath(path), false, `${path} must be blocked for employee`)
  }
  assert.equal(cashierAllowedPath('/attendance'), true)
})

test('employee account tab is not blocked by restricted cashier-device mode', () => {
  assert.equal(roleAccessRedirect('/attendance/account', 'employee', true), null)
  assert.equal(roleAccessRedirect('/attendance', 'employee', true), null)
  assert.equal(roleAccessRedirect('/pos', 'employee', true), '/attendance')
})

test('first account can preserve local data, but another pending owner cannot claim it', () => {
  assert.equal(isFirstCloudAttachment(null, null, 'owner-a'), true)
  assert.equal(isFirstCloudAttachment(null, 'owner-a', 'owner-a'), true)
  assert.equal(unlinkedAccountSwitchHasForeignData(null, 'owner-a', 'owner-b', true), true)
  assert.equal(unlinkedAccountSwitchHasForeignData(null, 'owner-a', 'owner-b', false), false)
})

test('new outlet switch clears only a known previously-synced cache after queue guards pass', () => {
  const verifiedCleanCache = {
    sourceStoreId: '5', targetStoreId: '7', hasLocalData: true,
    hasSyncedBefore: true, hasUnresolvedOutbox: false, hasUnuploadedPaymentEvidence: false,
  }
  assert.equal(mayClearKnownStoreCache(verifiedCleanCache), true)
  assert.equal(mayClearKnownStoreCache({ ...verifiedCleanCache, sourceStoreId: '7' }), false)
  assert.equal(mayClearKnownStoreCache({ ...verifiedCleanCache, sourceStoreId: null }), false)
  assert.equal(mayClearKnownStoreCache({ ...verifiedCleanCache, hasSyncedBefore: false }), false)
  assert.equal(mayClearKnownStoreCache({ ...verifiedCleanCache, hasUnresolvedOutbox: true }), false)
  assert.equal(mayClearKnownStoreCache({ ...verifiedCleanCache, hasUnuploadedPaymentEvidence: true }), false)
  assert.equal(mayClearKnownStoreCache({
    ...verifiedCleanCache,
    hasLocalData: false,
    hasSyncedBefore: false,
  }), true)
})

test('same Owner resumes only the known source outlet when local changes remain', () => {
  const source = {
    sourceStoreId: '14', sourceUserId: 'owner-a', incomingUserId: 'owner-a',
    sourceOutletAccessible: true, sourceOutletRole: 'owner', hasUnsentLocalChanges: true,
  }
  assert.equal(shouldResumeSourceOutlet(source), true)
  assert.equal(shouldResumeSourceOutlet({ ...source, incomingUserId: 'owner-b' }), false)
  assert.equal(shouldResumeSourceOutlet({ ...source, sourceOutletAccessible: false }), false)
  assert.equal(shouldResumeSourceOutlet({ ...source, hasUnsentLocalChanges: false }), false)
  assert.equal(shouldResumeSourceOutlet({ ...source, sourceOutletRole: 'cashier' }), false)
})

test('cashier account cannot silently reset unverified local data from another outlet', () => {
  assert.equal(classifyAccountRecovery({
    sourceStoreId: 'store-1',
    sourceUserId: 'cashier-old',
    nextStoreId: 'store-2',
    nextUserId: 'cashier-new',
    nextRole: 'cashier',
    restrictedDeviceMode: true,
    hasLocalData: true,
    hasUnresolvedOutbox: false,
    hasPaymentEvidenceQueue: false,
    hasSyncedBefore: false,
  }), 'unknown_source')

  assert.equal(classifyAccountRecovery({
    sourceStoreId: 'store-1',
    sourceUserId: 'cashier-old',
    nextStoreId: 'store-2',
    nextUserId: 'cashier-new',
    nextRole: 'cashier',
    restrictedDeviceMode: true,
    hasLocalData: true,
    hasUnresolvedOutbox: false,
    hasPaymentEvidenceQueue: false,
    hasSyncedBefore: true,
  }), null)
})
