export interface AppStateListenerHandle {
  remove(): Promise<void>
}

export interface AppStateSource {
  addListener(
    eventName: 'appStateChange',
    listener: (state: { isActive: boolean }) => void,
  ): Promise<AppStateListenerHandle>
}

export interface VisibilitySource {
  readonly visibilityState: string
  addEventListener(type: 'visibilitychange', listener: () => void): void
  removeEventListener(type: 'visibilitychange', listener: () => void): void
}

/** Coalesce simultaneous resume/network/checkout requests into one UI sync cycle. */
export function singleFlight<T>(run: () => Promise<T>): () => Promise<T> {
  let active: Promise<T> | null = null

  return () => {
    if (active) return active
    const current = Promise.resolve().then(run)
    active = current
    void current.finally(() => {
      if (active === current) active = null
    }).catch(() => {})
    return current
  }
}

export function waitWithin<T>(operation: Promise<T>, timeoutMs: number, message: string): Promise<T> {
  let timer: ReturnType<typeof setTimeout> | undefined
  return Promise.race([
    operation,
    new Promise<T>((_resolve, reject) => {
      timer = setTimeout(() => reject(new Error(message)), Math.max(0, timeoutMs))
    }),
  ]).finally(() => {
    if (timer) clearTimeout(timer)
  })
}

export function flushIsComplete(input: {
  pending: number
  failed: number
  evidence: number
  forceSync: boolean
  completedSync: boolean
}): boolean {
  return input.pending === 0 && input.failed === 0 && input.evidence === 0
    && (input.completedSync || !input.forceSync)
}

/** Re-sync when native app becomes active or a web/PWA document is visible. */
export async function attachResumeSyncTriggers(
  syncNow: () => void | Promise<void>,
  app: AppStateSource,
  documentTarget: VisibilitySource,
): Promise<() => Promise<void>> {
  let appHandle: AppStateListenerHandle | null = null
  try {
    appHandle = await app.addListener('appStateChange', ({ isActive }) => {
      if (isActive) void syncNow()
    })
  } catch {
    // Browser/PWA visibility listener remains available if native plugin fails.
  }

  const onVisibilityChange = () => {
    if (documentTarget.visibilityState === 'visible') void syncNow()
  }
  documentTarget.addEventListener('visibilitychange', onVisibilityChange)

  return async () => {
    documentTarget.removeEventListener('visibilitychange', onVisibilityChange)
    if (appHandle) await appHandle.remove()
  }
}
