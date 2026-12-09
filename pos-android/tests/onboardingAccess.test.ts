import assert from 'node:assert/strict'
import test from 'node:test'
import { cashierAllowedPath, isFirstCloudAttachment, mayClearKnownStoreCache, onboardingRedirect, shouldRedirectToLocalLock, unlinkedAccountSwitchHasForeignData } from '../src/services/auth/onboardingAccess.ts'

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

test('first account can preserve local data, but another pending owner cannot claim it', () => {
  assert.equal(isFirstCloudAttachment(null, null, 'owner-a'), true)
  assert.equal(isFirstCloudAttachment(null, 'owner-a', 'owner-a'), true)
  assert.equal(unlinkedAccountSwitchHasForeignData(null, 'owner-a', 'owner-b', true), true)
  assert.equal(unlinkedAccountSwitchHasForeignData(null, 'owner-a', 'owner-b', false), false)
})

test('new outlet switch clears only a known same-account cache after sync guards pass', () => {
  assert.equal(mayClearKnownStoreCache({ sourceStoreId: '5', sourceUserId: 'owner-a', targetStoreId: '7', incomingUserId: 'owner-a', hasLocalData: true }), true)
  assert.equal(mayClearKnownStoreCache({ sourceStoreId: '5', sourceUserId: 'owner-a', targetStoreId: '5', incomingUserId: 'owner-a', hasLocalData: true }), false)
  assert.equal(mayClearKnownStoreCache({ sourceStoreId: null, sourceUserId: 'owner-a', targetStoreId: '7', incomingUserId: 'owner-a', hasLocalData: true }), false)
  assert.equal(mayClearKnownStoreCache({ sourceStoreId: '5', sourceUserId: 'owner-a', targetStoreId: '7', incomingUserId: 'owner-b', hasLocalData: true }), false)
  assert.equal(mayClearKnownStoreCache({ sourceStoreId: null, sourceUserId: null, targetStoreId: '7', incomingUserId: 'owner-a', hasLocalData: false }), true)
})
