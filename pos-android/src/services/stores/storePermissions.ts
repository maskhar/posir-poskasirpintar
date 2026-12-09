import type { AccountStore } from '@/services/api/client'

/** Add outlet mengikuti aturan backend: platform admin atau Owner outlet aktif. */
export function mayCreateStore(stores: readonly Pick<AccountStore, 'role'>[], activeRole: string | null): boolean {
  return activeRole === 'superadmin' || stores.some((store) => store.role === 'owner' || store.role === 'superadmin')
}

/** Edit metadata hanya untuk anggota ber-role Owner pada outlet yang diedit. */
export function mayEditStore(role: string): boolean {
  return role === 'owner'
}
