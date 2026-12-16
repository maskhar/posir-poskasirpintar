/** UI route policy only; backend must enforce same pending-account restrictions. */
export function onboardingRedirect(input: {
  path: string
  authenticated: boolean
  pending: boolean
  storeSelectionRequired?: boolean
  restrictedDeviceMode: boolean
  online: boolean
  recoveryRequired?: boolean
}): string | null {
  const { path, authenticated, pending, restrictedDeviceMode, online, recoveryRequired, storeSelectionRequired } = input

  // An authenticated account must never browse or sync another account's
  // unsent local data while recovery of the original store is required.
  if (recoveryRequired && path !== '/connect' && !(pending && path === '/onboarding')) return '/connect'

  if (!authenticated && restrictedDeviceMode) {
    if (online && path !== '/connect') return '/connect'
    return null // Existing cashier lease may continue offline; role guard still limits routes.
  }
  if (!authenticated && path !== '/connect') return '/connect'
  if (authenticated && pending && path !== '/onboarding' && path !== '/connect') return '/onboarding'
  if (authenticated && !pending && storeSelectionRequired && path !== '/stores/select' && path !== '/connect') return '/stores/select'
  if (authenticated && !pending && path === '/onboarding') return '/'
  if (authenticated && !storeSelectionRequired && path === '/stores/select') return '/'
  return null
}

/** Authentication and setup must remain reachable even with a stale local PIN lock. */
export function shouldRedirectToLocalLock(input: {
  locked: boolean
  path: string
  authenticated: boolean
  pending: boolean
  storeSelectionRequired?: boolean
}): boolean {
  const { locked, path, authenticated, pending, storeSelectionRequired } = input
  if (!locked || path === '/lock') return false
  if ((!authenticated || pending) && (path === '/connect' || path === '/onboarding')) return false
  if (storeSelectionRequired && path === '/stores/select') return false
  return true
}

/** UI cashier ACL. Caller must first pass onboardingRedirect and PIN lock guard. */
export function cashierAllowedPath(path: string): boolean {
  return ['/pos', '/pos/scan', '/transactions', '/cashier', '/printer', '/attendance', '/connect', '/lock'].includes(path)
    || path.startsWith('/transactions/')
}

/** Employees get attendance and account-only screens, not POS/business data. */
export function employeeAllowedPath(path: string): boolean {
  return ['/attendance', '/attendance/account', '/connect', '/lock'].includes(path)
}

/** Periksa hak Karyawan lebih dulu karena mode perangkat terbatas juga berlaku untuk akun non-Owner. */
export function roleAccessRedirect(path: string, role: string | undefined, cashierMode: boolean): string | null {
  if (role === 'employee') return employeeAllowedPath(path) ? null : '/attendance'
  if (cashierMode && !cashierAllowedPath(path)) return '/pos'
  if (path === '/attendance' && !['employee', 'cashier'].includes(role ?? '')) return '/'
  if (path === '/attendance/account' && role !== 'employee') return '/'
  return null
}

/** Pending account has no store yet; only same account may attach local rows. */
export function unlinkedAccountSwitchHasForeignData(
  sourceStoreId: string | null,
  sourceUserId: string | null,
  incomingUserId: string,
  hasLocalData: boolean,
): boolean {
  return sourceStoreId === null && sourceUserId !== null
    && sourceUserId !== incomingUserId && hasLocalData
}

export function isFirstCloudAttachment(
  sourceStoreId: string | null,
  sourceUserId: string | null,
  incomingUserId: string,
): boolean {
  return sourceStoreId === null && (sourceUserId === null || sourceUserId === incomingUserId)
}

/** A cache may be cleared on outlet change only after its known source was synced and all queues are clean. */
export function mayClearKnownStoreCache(input: {
  sourceStoreId: string | null
  targetStoreId: string
  hasLocalData: boolean
  hasSyncedBefore: boolean
  hasUnresolvedOutbox: boolean
  hasUnuploadedPaymentEvidence: boolean
}): boolean {
  if (!input.hasLocalData) return true
  return input.sourceStoreId !== null
    && input.sourceStoreId !== input.targetStoreId
    && input.hasSyncedBefore
    && !input.hasUnresolvedOutbox
    && !input.hasUnuploadedPaymentEvidence
}

/** Resume only a known source outlet for the same Owner; never choose a new tenant implicitly. */
export function shouldResumeSourceOutlet(input: {
  sourceStoreId: string | null
  sourceUserId: string | null
  incomingUserId: string
  sourceOutletAccessible: boolean
  sourceOutletRole: string | undefined
  hasUnsentLocalChanges: boolean
}): boolean {
  return input.hasUnsentLocalChanges
    && input.sourceStoreId !== null
    && input.sourceUserId === input.incomingUserId
    && input.sourceOutletAccessible
    && input.sourceOutletRole === 'owner'
}

export type AccountRecoveryReason = 'different_account' | 'store_unavailable' | 'owner_required' | 'unknown_source' | 'incomplete_transition'

/** Assess local ownership before activating a cloud store or changing role. */
export function classifyAccountRecovery(input: {
  sourceStoreId: string | null
  sourceUserId: string | null
  nextStoreId: string | null
  nextUserId: string
  nextRole: string | undefined
  restrictedDeviceMode: boolean
  hasLocalData: boolean
  hasUnresolvedOutbox: boolean
  hasPaymentEvidenceQueue: boolean
  hasSyncedBefore: boolean
}): AccountRecoveryReason | null {
  const {
    sourceStoreId, sourceUserId, nextStoreId, nextUserId, nextRole,
    hasLocalData, hasUnresolvedOutbox, hasPaymentEvidenceQueue, hasSyncedBefore,
  } = input
  const hasUnsent = hasUnresolvedOutbox || hasPaymentEvidenceQueue
  // Missing account/store IDs make local business rows ambiguous. A cursor is
  // useful evidence of previous sync, but absence of one does not prove that
  // legacy rows belong to whichever Owner logs in next.
  if (!sourceStoreId && (hasSyncedBefore || !sourceUserId) && (hasLocalData || hasUnsent)) {
    return 'unknown_source'
  }
  if (!sourceStoreId && sourceUserId && sourceUserId !== nextUserId && (hasLocalData || hasUnsent)) {
    return 'different_account'
  }
  if (sourceStoreId && sourceUserId && sourceUserId !== nextUserId && hasUnsent) {
    return 'different_account'
  }
  // Cashier-only accounts enter their single assigned outlet automatically,
  // so they cannot first select/flush a known source outlet. Quarantine an
  // unverified local cache instead of deleting it during implicit auth switch.
  if (sourceStoreId && sourceStoreId !== nextStoreId
    && nextRole !== 'owner' && nextRole !== 'superadmin'
    && hasLocalData && !hasSyncedBefore) {
    return 'unknown_source'
  }
  if (sourceStoreId && !nextStoreId && (hasLocalData || hasUnsent)) return 'store_unavailable'
  // Untethered POS catalog and sales may only be attached by its first Owner.
  if (!sourceStoreId && (hasLocalData || hasUnsent) && nextStoreId && nextRole !== 'owner') {
    return 'owner_required'
  }
  // Same user + store remains the same owner of unsent rows even when promoted
  // from cashier to Owner; a stale restricted-device flag is not a new identity.
  if (hasUnsent && sourceStoreId && sourceStoreId !== nextStoreId) return 'different_account'
  if (hasUnsent && sourceStoreId && !sourceUserId) return 'different_account'

  return null
}
