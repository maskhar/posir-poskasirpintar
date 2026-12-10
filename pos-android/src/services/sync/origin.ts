export class SyncOriginMismatchError extends Error {
  readonly name = 'SyncOriginMismatchError'

  constructor() {
    super('Sinkronisasi ditahan: antrean berisi perubahan dari outlet lain atau asal outlet belum diketahui. Sistem menjaga transaksi agar tidak masuk ke outlet yang salah.')
  }
}

export function assertOutboxOriginsMatchActiveStore(
  sourceStoreIds: readonly (string | null)[],
  activeStoreId: string | null,
): asserts activeStoreId is string {
  if (!activeStoreId) throw new Error('Pilih outlet sebelum sinkronisasi dimulai.')
  if (sourceStoreIds.some((sourceStoreId) => sourceStoreId !== activeStoreId)) {
    throw new SyncOriginMismatchError()
  }
}
