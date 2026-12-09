import test from 'node:test'
import assert from 'node:assert/strict'
import { SettingsScopeMutations } from '@/stores/settings'

test('late outlet A response cannot overwrite outlet B after scope activation', async () => {
  const mutations = new SettingsScopeMutations()
  let version = 0
  const values = { qris: 'outlet-A' }

  const switchOutlet = mutations.run(async () => {
    version++
    values.qris = 'outlet-B'
  })
  const lateResponse = mutations.apply(0, () => version, async () => { values.qris = 'outlet-A-stale' })
  await switchOutlet
  assert.deepEqual(await lateResponse, { applied: false })
  assert.equal(values.qris, 'outlet-B')
})

test('scope activation waits for queued prior write before copying the prior outlet cache', async () => {
  const mutations = new SettingsScopeMutations()
  let releaseWrite: (() => void) | undefined
  const blockedWrite = new Promise<void>((resolve) => { releaseWrite = resolve })
  const events: string[] = []

  const oldOutletWrite = mutations.run(async () => {
    events.push('start A write')
    await blockedWrite
    events.push('finish A write')
  })
  const switchOutlet = mutations.run(async () => { events.push('read A and activate B') })
  await Promise.resolve()
  assert.deepEqual(events, ['start A write'])
  releaseWrite?.()
  await Promise.all([oldOutletWrite, switchOutlet])
  assert.deepEqual(events, ['start A write', 'finish A write', 'read A and activate B'])
})
