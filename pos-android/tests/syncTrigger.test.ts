import assert from 'node:assert/strict'
import test from 'node:test'
import {
  attachResumeSyncTriggers,
  flushIsComplete,
  singleFlight,
  waitWithin,
  type AppStateListenerHandle,
  type AppStateSource,
  type VisibilitySource,
} from '../src/services/sync/trigger.ts'

class FakeApp implements AppStateSource {
  listener: ((state: { isActive: boolean }) => void) | null = null
  removed = false

  async addListener(
    _eventName: 'appStateChange',
    listener: (state: { isActive: boolean }) => void,
  ): Promise<AppStateListenerHandle> {
    this.listener = listener
    return { remove: async () => { this.removed = true } }
  }
}

class FakeDocument implements VisibilitySource {
  visibilityState = 'hidden'
  listener: (() => void) | null = null
  removed = false

  addEventListener(_type: 'visibilitychange', listener: () => void): void {
    this.listener = listener
  }

  removeEventListener(_type: 'visibilitychange', listener: () => void): void {
    if (this.listener === listener) this.removed = true
  }
}

test('sync trigger single-flight shares overlapping requests and allows next cycle', async () => {
  let calls = 0
  let finish!: () => void
  const request = singleFlight(() => {
    calls += 1
    return new Promise<void>((resolve) => { finish = resolve })
  })

  const first = request()
  const duplicate = request()
  assert.strictEqual(first, duplicate)
  await Promise.resolve()
  assert.equal(calls, 1)
  finish()
  await first

  const next = request()
  await Promise.resolve()
  assert.equal(calls, 2)
  finish()
  await next
})

test('native resume and visible document trigger sync; background state does not', async () => {
  const app = new FakeApp()
  const doc = new FakeDocument()
  let calls = 0
  const remove = await attachResumeSyncTriggers(() => { calls += 1 }, app, doc)

  app.listener?.({ isActive: false })
  assert.equal(calls, 0)
  app.listener?.({ isActive: true })
  assert.equal(calls, 1)

  doc.visibilityState = 'hidden'
  doc.listener?.()
  assert.equal(calls, 1)
  doc.visibilityState = 'visible'
  doc.listener?.()
  assert.equal(calls, 2)

  await remove()
  assert.equal(app.removed, true)
  assert.equal(doc.removed, true)
})

test('document visibility trigger remains when Capacitor app listener is unavailable', async () => {
  const app: AppStateSource = {
    async addListener() { throw new Error('plugin unavailable') },
  }
  const doc = new FakeDocument()
  let calls = 0
  const remove = await attachResumeSyncTriggers(() => { calls += 1 }, app, doc)

  doc.visibilityState = 'visible'
  doc.listener?.()
  assert.equal(calls, 1)

  await remove()
  assert.equal(doc.removed, true)
})

test('sync flush wait rejects at deadline without cancelling the underlying operation', async () => {
  let finish!: () => void
  const operation = new Promise<void>((resolve) => { finish = resolve })
  await assert.rejects(waitWithin(operation, 1, 'flush timed out'), /flush timed out/)
  finish()
  await operation
})

test('clean local queues permit logout offline, but unresolved queues fail closed', () => {
  assert.equal(flushIsComplete({ pending: 0, failed: 0, evidence: 0, forceSync: false, completedSync: false }), true)
  assert.equal(flushIsComplete({ pending: 1, failed: 0, evidence: 0, forceSync: false, completedSync: false }), false)
  assert.equal(flushIsComplete({ pending: 0, failed: 1, evidence: 0, forceSync: false, completedSync: false }), false)
  assert.equal(flushIsComplete({ pending: 0, failed: 0, evidence: 1, forceSync: false, completedSync: false }), false)
})

test('forced source-outlet flush requires one completed sync cycle even when local queues are clean', () => {
  assert.equal(flushIsComplete({ pending: 0, failed: 0, evidence: 0, forceSync: true, completedSync: false }), false)
  assert.equal(flushIsComplete({ pending: 0, failed: 0, evidence: 0, forceSync: true, completedSync: true }), true)
})
