import assert from 'node:assert/strict'
import test from 'node:test'
import { assertOutboxOriginsMatchActiveStore, SyncOriginMismatchError } from '../src/services/sync/origin.ts'

test('empty queue is safe for the active outlet', () => {
  assert.doesNotThrow(() => assertOutboxOriginsMatchActiveStore([], '14'))
})

test('matching queue provenance may be synchronized', () => {
  assert.doesNotThrow(() => assertOutboxOriginsMatchActiveStore(['14', '14'], '14'))
})

test('queue from another outlet is held before request dispatch', () => {
  assert.throws(
    () => assertOutboxOriginsMatchActiveStore(['14'], '15'),
    SyncOriginMismatchError,
  )
})

test('unknown legacy queue provenance is held', () => {
  assert.throws(
    () => assertOutboxOriginsMatchActiveStore([null], '14'),
    SyncOriginMismatchError,
  )
})

test('synchronization requires an explicitly selected outlet', () => {
  assert.throws(() => assertOutboxOriginsMatchActiveStore([], null), /Pilih outlet/)
})
