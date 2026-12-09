<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { Link, router, useForm, usePage } from '@inertiajs/vue3'
import { watchDebounced } from '@vueuse/core'
import { AlertTriangle, Eye, EyeOff, KeyRound, LoaderCircle, Plus, Search, ShieldCheck, ShieldOff, Store, Trash2, UserRoundX, Users } from '@lucide/vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Card from '@/Components/ui/Card.vue'
import Badge from '@/Components/ui/Badge.vue'
import Button from '@/Components/ui/Button.vue'
import EmptyState from '@/Components/ui/EmptyState.vue'
import FormField from '@/Components/ui/FormField.vue'
import Input from '@/Components/ui/Input.vue'
import Pagination from '@/Components/ui/Pagination.vue'
import { formatNumber } from '@/lib/utils'
import type { Paginated, SharedProps } from '@/types'

interface UserRow {
  id: number
  name: string
  email: string
  owned_stores_count: number
  is_superadmin: boolean
  is_active: boolean
}
interface StoreRow {
  id: number
  name: string
  archived_at?: string | null
  cashiers: UserRow[]
}
interface OwnerGroup { owner: UserRow; stores: StoreRow[] }
interface DeletionImpact {
  user_id: number
  impact_fingerprint: string
  owned_stores: Array<{ id: number; name: string }>
  owned_stores_count: number
  exclusive_members: Array<{ id: number; name: string; email: string }>
  shared_members: Array<{ id: number; name: string; email: string }>
  member_stores?: Array<{ id: number; name: string; owner_name?: string }>
  member_stores_count?: number
  business_rows: number
  storage_files: number
  storage_bytes: number
  target_avatar_files: number
  blocked_reason: string | null
}
const props = defineProps<{
  owners: Paginated<OwnerGroup>
  other_users: Paginated<UserRow>
  filters: { q: string }
  destructive_actions_enabled?: boolean
  pending_user_purges?: Array<{ id: string; users_deleted: number; stores_deleted: number; created_at: string }>
}>()
const page = usePage<SharedProps>()
const currentUserId = computed(() => page.props.auth.user?.id)
const search = ref(props.filters.q)
const pending = ref<string | null>(null)
const actionError = ref('')
const createFormOpen = ref(false)
const createOwnerForm = useForm({
  name: '', email: '', store_name: '', password: '', password_confirmation: '',
})
const temporaryPasswordUser = ref<UserRow | null>(null)
const passwordToShare = ref<{ name: string; email: string; password: string } | null>(null)
const passwordCopied = ref(false)
const temporaryPasswordHeading = ref<HTMLElement | null>(null)
const temporaryPasswordErrorSummary = ref<HTMLElement | null>(null)
const temporaryPasswordVisible = ref(false)
const temporaryPasswordForm = useForm({
  current_password: '', password: '', password_confirmation: '',
})
const permanentDeleteUser = ref<UserRow | null>(null)
const permanentDeleteImpact = ref<DeletionImpact | null>(null)
const permanentDeleteLoading = ref(false)
const permanentDeleteError = ref('')
const permanentDeleteRateLimitError = ref('')
const permanentDeleteHeading = ref<HTMLElement | null>(null)
const permanentDeleteForm = useForm({
  confirmation_email: '', confirmation_phrase: '', password: '', reason: '',
  backup_reference: '', acknowledge_irreversible: false, impact_fingerprint: '',
})
const permanentDeletePasswordVisible = ref(false)
const permanentDeleteNotice = ref('')
const permanentDeleteNeedsReconfirmation = ref(false)
const permanentDeleteRequest = ref<AbortController | null>(null)
const retryingPurgeId = ref<string | null>(null)
const purgeRetryForm = useForm({ password: '' })
const destructiveEnabled = computed(() => props.destructive_actions_enabled === true)
const permanentDeleteCanSubmit = computed(() => {
  const user = permanentDeleteUser.value
  const form = permanentDeleteForm
  const impact = permanentDeleteImpact.value
  return !!user && !!impact && !impact.blocked_reason && destructiveEnabled.value
    && !!impact.impact_fingerprint && form.impact_fingerprint === impact.impact_fingerprint
    && form.confirmation_email === user.email
    && form.confirmation_phrase === `HAPUS ${user.id}`
    && form.password.length > 0 && form.reason.trim().length >= 10
    && form.backup_reference.trim().length >= 8 && form.acknowledge_irreversible
    && !form.processing
})

function formatBytes(bytes: number): string {
  if (bytes < 1024) return `${formatNumber(bytes)} B`
  const units = ['KB', 'MB', 'GB', 'TB']
  let value = bytes / 1024
  let unit = 0
  while (value >= 1024 && unit < units.length - 1) { value /= 1024; unit++ }
  return `${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 1 }).format(value)} ${units[unit]}`
}

function retryAfterMessage(headers: Record<string, string>): string {
  const value = Object.entries(headers).find(([name]) => name.toLowerCase() === 'retry-after')?.[1]
  if (!value) return 'Tunggu sebentar sebelum mencoba lagi.'
  const seconds = /^\d+$/.test(value.trim())
    ? Number(value.trim())
    : Math.ceil((Date.parse(value) - Date.now()) / 1000)
  if (!Number.isFinite(seconds) || seconds <= 0) return 'Tunggu sebentar sebelum mencoba lagi.'
  return seconds <= 60 ? `Tunggu ${seconds} detik sebelum mencoba lagi.` : `Tunggu sekitar ${Math.ceil(seconds / 60)} menit sebelum mencoba lagi.`
}

async function loadPermanentDeleteImpact(user: UserRow) {
  permanentDeleteImpact.value = null
  permanentDeleteForm.impact_fingerprint = ''
  permanentDeleteRequest.value?.abort()
  const request = new AbortController()
  permanentDeleteRequest.value = request
  permanentDeleteLoading.value = true
  try {
    const response = await fetch(route('admin.users.deletion-impact', user.id), {
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
      signal: request.signal,
    })
    if (response.status === 429) throw new Error(`Terlalu banyak permintaan pratinjau. ${retryAfterMessage(Object.fromEntries(response.headers.entries()))}`)
    const data = await response.json() as DeletionImpact | { message?: string }
    if (!response.ok) throw new Error('message' in data && data.message ? data.message : 'Dampak penghapusan tidak dapat dimuat. Coba lagi.')
    if (!('impact_fingerprint' in data) || typeof data.impact_fingerprint !== 'string' || !data.impact_fingerprint)
      throw new Error('Token konfirmasi dampak tidak tersedia. Muat ulang halaman lalu coba lagi.')
    if (permanentDeleteRequest.value === request) {
      permanentDeleteImpact.value = data as DeletionImpact
      permanentDeleteForm.impact_fingerprint = data.impact_fingerprint
    }
  } catch (error) {
    if (permanentDeleteRequest.value === request && !(error instanceof Error && error.name === 'AbortError'))
      permanentDeleteError.value = error instanceof Error ? error.message : 'Dampak penghapusan tidak dapat dimuat.'
  } finally {
    if (permanentDeleteRequest.value === request) { permanentDeleteLoading.value = false; permanentDeleteRequest.value = null }
  }
}

async function openPermanentDelete(user: UserRow) {
  if (user.id === currentUserId.value || user.is_superadmin || pending.value !== null) return
  permanentDeleteNotice.value = ''
  permanentDeleteNeedsReconfirmation.value = false
  permanentDeleteError.value = ''
  permanentDeleteRateLimitError.value = ''
  permanentDeleteForm.reset()
  permanentDeleteForm.clearErrors()
  permanentDeletePasswordVisible.value = false
  permanentDeleteUser.value = user
  await nextTick()
  permanentDeleteHeading.value?.focus()
  await loadPermanentDeleteImpact(user)
}

async function refreshPermanentDeleteImpact() {
  const user = permanentDeleteUser.value
  if (!user) return
  permanentDeleteError.value = ''
  permanentDeleteRateLimitError.value = ''
  permanentDeleteForm.clearErrors()
  permanentDeleteForm.confirmation_email = ''
  permanentDeleteForm.confirmation_phrase = ''
  permanentDeleteForm.password = ''
  permanentDeleteForm.acknowledge_irreversible = false
  await loadPermanentDeleteImpact(user)
}

function closePermanentDelete() {
  if (permanentDeleteForm.processing) return
  permanentDeleteRequest.value?.abort()
  permanentDeleteRequest.value = null
  permanentDeleteUser.value = null
  permanentDeleteImpact.value = null
  permanentDeleteError.value = ''
  permanentDeleteRateLimitError.value = ''
  permanentDeleteForm.reset()
  permanentDeleteForm.clearErrors()
  permanentDeletePasswordVisible.value = false
}

function submitPermanentDelete() {
  const user = permanentDeleteUser.value
  if (!user || !permanentDeleteCanSubmit.value) return
  permanentDeleteRateLimitError.value = ''
  permanentDeleteForm.delete(route('admin.users.delete-permanent', user.id), {
    preserveScroll: true,
    onSuccess: (responsePage) => {
      const flash = responsePage.props.flash as SharedProps['flash'] | undefined
      if (!flash?.success) {
        permanentDeleteError.value = flash?.error ?? 'Penghapusan belum berhasil. Periksa status lalu coba lagi.'
        permanentDeleteForm.reset('password')
        if (flash?.error?.includes('dampak') || flash?.error?.includes('berubah')) {
          permanentDeleteNeedsReconfirmation.value = true
          void refreshPermanentDeleteImpact()
        }
        return
      }
      permanentDeleteNotice.value = flash.success
      permanentDeleteError.value = ''
      permanentDeleteUser.value = null
      permanentDeleteImpact.value = null
      permanentDeleteForm.reset()
      permanentDeleteForm.clearErrors()
      actionError.value = ''
    },
    onError: async () => {
      if (permanentDeleteForm.errors.impact_fingerprint) {
        permanentDeleteNeedsReconfirmation.value = true
        permanentDeleteError.value = 'Dampak penghapusan berubah. Rincian terbaru sedang dimuat; tinjau ulang dan konfirmasi lagi.'
        await refreshPermanentDeleteImpact()
      }
      await nextTick()
      permanentDeleteHeading.value?.focus()
    },
    onHttpException: (response) => {
      if (response.status !== 429) return
      permanentDeleteForm.reset('password')
      permanentDeleteRateLimitError.value = `Permintaan hapus dibatasi sementara. ${retryAfterMessage(response.headers)} Periksa daftar akun dan pembersihan data tertunda sebelum mengulang; permintaan sebelumnya mungkin sudah berhasil.`
      void nextTick(() => permanentDeleteHeading.value?.focus())
      return false
    },
  })
}

function submitPurgeRetry() {
  if (!retryingPurgeId.value || !purgeRetryForm.password) return
  purgeRetryForm.post(route('admin.users.purge.retry', retryingPurgeId.value), {
    preserveScroll: true,
    onSuccess: (responsePage) => {
      const flash = responsePage.props.flash as SharedProps['flash'] | undefined
      if (!flash?.success) { purgeRetryForm.reset('password'); return }
      retryingPurgeId.value = null
      purgeRetryForm.reset()
    },
    onError: () => purgeRetryForm.reset('password'),
  })
}

function onPermanentDeleteKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape' && permanentDeleteUser.value && !permanentDeleteForm.processing) closePermanentDelete()
}
onMounted(() => window.addEventListener('keydown', onPermanentDeleteKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', onPermanentDeleteKeydown))

watchDebounced(search, () => {
  router.get(route('admin.users.index'), { q: search.value || undefined }, {
    preserveState: true, preserveScroll: true, replace: true,
  })
}, { debounce: 350 })

function submitAction(key: string, url: string, data: { active?: boolean } = {}) {
  actionError.value = ''
  pending.value = key
  router.post(url, data, {
    preserveScroll: true,
    onError: () => { actionError.value = 'Tindakan gagal. Periksa pesan kesalahan lalu coba lagi.' },
    onFinish: () => { pending.value = null },
  })
}
function changeStatus(user: UserRow) {
  if (user.id === currentUserId.value || (user.is_active && user.owned_stores_count > 0)) return
  const verb = user.is_active ? 'Nonaktifkan' : 'Aktifkan kembali'
  if (!window.confirm(`${verb} akun ${user.name} (${user.email})? ${user.is_active ? 'Pengguna tidak bisa masuk lagi. Transaksi dan data toko tetap tersimpan.' : 'Pengguna bisa masuk kembali.'}`)) return
  submitAction(`status-${user.id}`, route('admin.users.status', user.id), { active: !user.is_active })
}
function sendReset(user: UserRow) {
  if (!window.confirm(`Kirim tautan reset password sekali pakai ke ${user.email}? Password lama tidak ditampilkan.`)) return
  submitAction(`reset-${user.id}`, route('admin.users.password-reset', user.id))
}
async function openTemporaryPassword(user: UserRow) {
  if (!user.is_active || user.id === currentUserId.value) return
  temporaryPasswordForm.reset()
  temporaryPasswordForm.clearErrors()
  temporaryPasswordVisible.value = false
  temporaryPasswordUser.value = user
  await nextTick()
  temporaryPasswordHeading.value?.focus()
  temporaryPasswordHeading.value?.scrollIntoView({ block: 'center' })
}
function closeTemporaryPassword() {
  temporaryPasswordForm.reset()
  temporaryPasswordForm.clearErrors()
  temporaryPasswordVisible.value = false
  temporaryPasswordUser.value = null
}
function saveTemporaryPassword() {
  const target = temporaryPasswordUser.value
  if (!target) return
  actionError.value = ''
  const temporaryPassword = temporaryPasswordForm.password
  temporaryPasswordForm.post(route('admin.users.password-temporary', target.id), {
    preserveScroll: true,
    onSuccess: (responsePage) => {
      const flash = responsePage.props.flash as SharedProps['flash'] | undefined
      if (!flash?.success) {
        actionError.value = flash?.error ?? 'Password sementara tidak disimpan. Periksa status akun lalu coba lagi.'
        temporaryPasswordForm.reset('current_password')
        return
      }
      actionError.value = ''
      passwordToShare.value = { name: target.name, email: target.email, password: temporaryPassword }
      passwordCopied.value = false
      temporaryPasswordForm.reset()
      temporaryPasswordVisible.value = false
      temporaryPasswordUser.value = null
    },
    onError: async () => {
      temporaryPasswordForm.reset('current_password')
      await nextTick()
      temporaryPasswordErrorSummary.value?.focus()
    },
  })
}
async function copyPasswordToShare() {
  if (!passwordToShare.value) return
  try {
    await navigator.clipboard.writeText(passwordToShare.value.password)
    passwordCopied.value = true
  } catch {
    passwordCopied.value = false
  }
}
function revoke(store: StoreRow, cashier: UserRow) {
  if (!window.confirm(`Cabut akses ${cashier.name} dari ${store.name}? Akun tetap aktif dan akses toko lain tidak berubah.`)) return
  submitAction(`revoke-${store.id}-${cashier.id}`, route('admin.stores.members.revoke', [store.id, cashier.id]))
}
function toggleSuperadmin(user: UserRow) {
  if (user.id === currentUserId.value) return
  if (!window.confirm(user.is_superadmin
    ? `Cabut status superadmin dari ${user.name}?`
    : `Jadikan ${user.name} superadmin? Ia bisa melihat data semua toko.`)) return
  submitAction(`superadmin-${user.id}`, route('admin.users.superadmin', user.id))
}
function createOwner() {
  createOwnerForm.post(route('admin.users.store'), {
    preserveScroll: true,
    onSuccess: () => { createOwnerForm.reset(); createFormOpen.value = false },
  })
}
</script>

<template>
  <AdminLayout title="Pengguna" :subtitle="`${formatNumber(owners.total)} Owner`">
    <template #actions>
      <Button variant="outline" :aria-expanded="createFormOpen" @click="createFormOpen = !createFormOpen">
        <Plus class="size-4" aria-hidden="true" />{{ createFormOpen ? 'Tutup form' : 'Buat Owner' }}
      </Button>
    </template>

    <Card v-if="passwordToShare" class="mb-5 border-warning">
      <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
          <p class="font-semibold text-ink">Password sementara tersimpan untuk {{ passwordToShare.name }}</p>
          <p class="mt-1 text-sm text-ink-muted">Bagikan ke {{ passwordToShare.email }} lewat saluran privat. Password hanya tampil sampai pesan ditutup atau halaman ditinggalkan. Pengguna wajib mengubahnya setelah login.</p>
          <p class="mt-2 font-mono text-sm text-ink"><span class="font-sans font-medium">Password:</span> {{ passwordToShare.password }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
          <Button type="button" variant="outline" @click="copyPasswordToShare">{{ passwordCopied ? 'Tersalin' : 'Salin password' }}</Button>
          <Button type="button" variant="ghost" @click="passwordToShare = null; passwordCopied = false">Tutup</Button>
        </div>
      </div>
      <p class="mt-2 text-xs text-ink-muted">Tidak dikirim otomatis lewat email atau disimpan pada pesan sukses server.</p>
    </Card>

    <Card v-if="createFormOpen" title="Buat akun Owner" description="Akun baru langsung mendapat toko pertama dan akses Owner.">
      <form class="space-y-4" @submit.prevent="createOwner">
        <div class="grid gap-4 sm:grid-cols-2">
          <FormField label="Nama Owner" :error="createOwnerForm.errors.name" required>
            <Input v-model="createOwnerForm.name" autocomplete="name" :invalid="!!createOwnerForm.errors.name" />
          </FormField>
          <FormField label="Email login" :error="createOwnerForm.errors.email" required>
            <Input v-model="createOwnerForm.email" type="email" autocomplete="email" :invalid="!!createOwnerForm.errors.email" />
          </FormField>
          <FormField label="Nama toko pertama" :error="createOwnerForm.errors.store_name" required>
            <Input v-model="createOwnerForm.store_name" :invalid="!!createOwnerForm.errors.store_name" />
          </FormField>
          <FormField label="Password awal" :error="createOwnerForm.errors.password" hint="Minimal 12 karakter. Bagikan lewat saluran privat." required>
            <Input v-model="createOwnerForm.password" type="password" autocomplete="new-password" :invalid="!!createOwnerForm.errors.password" />
          </FormField>
          <FormField label="Konfirmasi password" :error="createOwnerForm.errors.password_confirmation" required>
            <Input v-model="createOwnerForm.password_confirmation" type="password" autocomplete="new-password" :invalid="!!createOwnerForm.errors.password_confirmation" />
          </FormField>
        </div>
        <div class="flex flex-wrap justify-end gap-2">
          <Button type="button" variant="ghost" :disabled="createOwnerForm.processing" @click="createFormOpen = false">Batal</Button>
          <Button type="submit" :disabled="createOwnerForm.processing">{{ createOwnerForm.processing ? 'Membuat…' : 'Buat Owner dan toko' }}</Button>
        </div>
      </form>
    </Card>

    <Card v-if="permanentDeleteNotice" class="mb-5 border-success" role="status">
      <p class="text-sm text-ink">{{ permanentDeleteNotice }}</p>
    </Card>

    <Card v-if="pending_user_purges?.length" title="Pembersihan data akun tertunda" description="Data akun sudah diproses, tetapi sebagian file penyimpanan perlu dibersihkan ulang." class="mb-5">
      <ul class="space-y-2">
        <li v-for="job in pending_user_purges" :key="job.id" class="flex flex-wrap items-center gap-3 rounded-xl border border-warning/40 bg-warning/10 p-3 text-sm text-ink">
          <AlertTriangle class="size-4 shrink-0 text-warning" aria-hidden="true" />
          <span class="min-w-0 flex-1">Pembersihan tertunda · {{ job.users_deleted }} akun, {{ job.stores_deleted }} toko · {{ job.created_at }}</span>
          <Button v-if="retryingPurgeId !== job.id" variant="outline" size="md" @click="retryingPurgeId = job.id; purgeRetryForm.reset()"><LoaderCircle class="size-4" aria-hidden="true" />Ulangi pembersihan</Button>
          <form v-else class="flex w-full flex-wrap items-end gap-2" @submit.prevent="submitPurgeRetry">
            <label class="min-w-56 flex-1 space-y-1"><span class="block text-xs font-medium">Password Superadmin untuk mengulang</span><Input v-model="purgeRetryForm.password" type="password" autocomplete="current-password" required :invalid="!!purgeRetryForm.errors.password" /><span v-if="purgeRetryForm.errors.password" class="text-xs text-danger" role="alert">{{ purgeRetryForm.errors.password }}</span></label>
            <Button type="submit" variant="outline" :disabled="purgeRetryForm.processing || !purgeRetryForm.password">{{ purgeRetryForm.processing ? 'Memeriksa…' : 'Konfirmasi ulang' }}</Button>
            <Button type="button" variant="ghost" :disabled="purgeRetryForm.processing" @click="retryingPurgeId = null; purgeRetryForm.reset()">Batal</Button>
          </form>
        </li>
      </ul>
    </Card>

    <Card flush>
      <div class="border-b border-border p-4">
        <label for="user-search" class="mb-2 block text-sm font-medium text-ink">Cari pengguna atau toko</label>
        <div class="relative max-w-md">
          <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-ink-subtle" aria-hidden="true" />
          <input id="user-search" v-model="search" type="search" placeholder="Nama Owner, Kasir, email, atau toko"
            class="h-11 w-full rounded-xl border border-border-strong bg-surface-raised pr-3 pl-9 text-sm text-ink placeholder:text-ink-subtle focus:border-brand focus:outline-2 focus:outline-brand" />
        </div>
        <p class="mt-2 text-xs text-ink-muted">Akses Kasir diatur per toko. Menonaktifkan akun berlaku untuk semua toko. Reset via email mengirim tautan sekali pakai jika SMTP aktif; password manual dibagikan sendiri lewat saluran privat, bukan dikirim sebagai teks lewat email.</p>
        <p v-if="actionError" role="alert" class="mt-2 text-sm text-danger">{{ actionError }}</p>
      </div>

      <section v-if="temporaryPasswordUser" class="border-b border-border bg-surface-sunken p-4 sm:p-5" aria-labelledby="temporary-password-heading">
        <h2 id="temporary-password-heading" ref="temporaryPasswordHeading" tabindex="-1" class="text-base font-semibold text-ink focus:outline-2 focus:outline-brand">Atur password sementara untuk {{ temporaryPasswordUser.name }}</h2>
        <p class="mt-1 text-sm text-ink-muted">Akun {{ temporaryPasswordUser.email }} akan keluar dari semua perangkat. Password baru tampil sekali setelah berhasil disimpan; bagikan lewat saluran privat. Pengguna wajib menggantinya saat masuk berikutnya.</p>
        <form class="mt-4 space-y-4" @submit.prevent="saveTemporaryPassword">
          <div v-if="Object.keys(temporaryPasswordForm.errors).length" ref="temporaryPasswordErrorSummary" tabindex="-1" role="alert" class="rounded-lg border border-danger p-3 text-sm text-danger focus:outline-2 focus:outline-brand">
            <p>Periksa kolom yang ditandai sebelum menyimpan:</p>
            <ul class="mt-1 list-disc pl-5">
              <li v-if="temporaryPasswordForm.errors.current_password"><a href="#admin-current-password" class="underline">Password Superadmin saat ini</a></li>
              <li v-if="temporaryPasswordForm.errors.password"><a href="#admin-temporary-password" class="underline">Password sementara</a></li>
              <li v-if="temporaryPasswordForm.errors.password_confirmation"><a href="#admin-temporary-confirmation" class="underline">Konfirmasi password sementara</a></li>
            </ul>
          </div>
          <div class="grid gap-4 sm:grid-cols-2">
            <FormField label="Password Superadmin saat ini" :error="temporaryPasswordForm.errors.current_password" required>
              <Input id="admin-current-password" v-model="temporaryPasswordForm.current_password" type="password" autocomplete="current-password" :invalid="!!temporaryPasswordForm.errors.current_password" />
            </FormField>
            <FormField label="Password sementara" :error="temporaryPasswordForm.errors.password" hint="Minimal 12 karakter. Akan ditampilkan sekali setelah tersimpan." required>
              <Input id="admin-temporary-password" v-model="temporaryPasswordForm.password" :type="temporaryPasswordVisible ? 'text' : 'password'" autocomplete="new-password" :invalid="!!temporaryPasswordForm.errors.password" />
            </FormField>
            <FormField label="Konfirmasi password sementara" :error="temporaryPasswordForm.errors.password_confirmation" required>
              <Input id="admin-temporary-confirmation" v-model="temporaryPasswordForm.password_confirmation" :type="temporaryPasswordVisible ? 'text' : 'password'" autocomplete="new-password" :invalid="!!temporaryPasswordForm.errors.password_confirmation" />
            </FormField>
          </div>
          <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 text-sm text-ink-muted">
            <input v-model="temporaryPasswordVisible" type="checkbox" class="size-4 accent-brand" />
            <component :is="temporaryPasswordVisible ? EyeOff : Eye" class="size-4" aria-hidden="true" />
            {{ temporaryPasswordVisible ? 'Sembunyikan password' : 'Tampilkan password' }}
          </label>
          <div class="flex flex-wrap justify-end gap-2">
            <Button type="button" variant="ghost" :disabled="temporaryPasswordForm.processing" @click="closeTemporaryPassword">Batal</Button>
            <Button type="submit" :disabled="temporaryPasswordForm.processing">{{ temporaryPasswordForm.processing ? 'Menyimpan…' : 'Simpan password sementara' }}</Button>
          </div>
        </form>
      </section>

      <EmptyState v-if="!owners.data.length && !other_users.data.length" :icon="Users" title="Tidak ada pengguna" description="Coba kata kunci lain." />

      <div v-for="group in owners.data" :key="group.owner.id" class="border-b border-border p-4 sm:p-5">
        <div class="flex flex-wrap items-start justify-between gap-4">
          <div class="min-w-0">
            <h2 class="break-words text-sm font-semibold text-ink">{{ group.owner.name }} <Badge tone="brand">Owner</Badge> <Badge v-if="!group.owner.is_active" tone="warning">Nonaktif</Badge></h2>
            <p class="break-all text-xs text-ink-muted">{{ group.owner.email }}</p>
          </div>
          <div class="flex flex-wrap gap-2">
            <Button variant="outline" size="sm" :disabled="pending !== null || !group.owner.is_active" @click="sendReset(group.owner)"><KeyRound class="size-3.5" aria-hidden="true" />{{ pending === `reset-${group.owner.id}` ? 'Mengirim…' : 'Kirim tautan reset via email' }}</Button>
            <Button variant="outline" size="sm" :disabled="pending !== null || !group.owner.is_active || group.owner.id === currentUserId" @click="openTemporaryPassword(group.owner)">Atur password sementara</Button>
            <Button variant="outline" size="sm" :disabled="pending !== null || group.owner.id === currentUserId || (group.owner.is_active && group.owner.owned_stores_count > 0)" @click="changeStatus(group.owner)"><UserRoundX class="size-3.5" aria-hidden="true" />{{ group.owner.is_active ? 'Nonaktifkan akun' : 'Aktifkan akun' }}</Button>
            <Button variant="outline" size="sm" :disabled="pending !== null || group.owner.id === currentUserId" @click="toggleSuperadmin(group.owner)"><component :is="group.owner.is_superadmin ? ShieldOff : ShieldCheck" class="size-3.5" aria-hidden="true" />{{ group.owner.is_superadmin ? 'Cabut superadmin' : 'Jadikan superadmin' }}</Button>
            <Button v-if="destructiveEnabled && !group.owner.is_superadmin && group.owner.id !== currentUserId" variant="danger" size="md" :disabled="pending !== null || permanentDeleteForm.processing" @click="openPermanentDelete(group.owner)"><Trash2 class="size-4" aria-hidden="true" />Hapus permanen</Button>
          </div>
        </div>
        <p v-if="group.owner.is_active && group.owner.owned_stores_count > 0" class="mt-2 text-xs text-ink-muted">Untuk menonaktifkan Owner, pindahkan kepemilikan atau arsipkan seluruh tokonya dahulu.</p>
        <div class="mt-4 space-y-3 border-l-2 border-border pl-3 sm:ml-4 sm:pl-5">
          <section v-for="store in group.stores" :key="store.id" class="rounded-xl border border-border bg-surface p-3 sm:p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <h3 class="flex items-center gap-2 text-sm font-medium text-ink"><Store class="size-4 text-ink-muted" aria-hidden="true" /><Link :href="route('admin.stores.show', store.id)" class="rounded focus-visible:outline-2 focus-visible:outline-brand hover:underline">{{ store.name }}</Link><Badge v-if="store.archived_at" tone="warning">Arsip</Badge></h3>
              <span class="text-xs text-ink-muted">{{ formatNumber(store.cashiers.length) }} Kasir</span>
            </div>
            <p v-if="!store.cashiers.length" class="mt-3 text-xs text-ink-muted">Belum ada Kasir di toko ini.</p>
            <ul v-else class="mt-3 divide-y divide-border">
              <li v-for="cashier in store.cashiers" :key="cashier.id" class="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0">
                <div class="min-w-0"><p class="text-sm font-medium text-ink">{{ cashier.name }} <Badge v-if="!cashier.is_active" tone="warning">Nonaktif</Badge></p><p class="break-all text-xs text-ink-muted">{{ cashier.email }}</p></div>
                <div class="flex flex-wrap gap-2">
                  <Button variant="outline" size="sm" :disabled="pending !== null" @click="revoke(store, cashier)">{{ pending === `revoke-${store.id}-${cashier.id}` ? 'Mencabut…' : 'Cabut dari toko' }}</Button>
                  <Button variant="outline" size="sm" :disabled="pending !== null || !cashier.is_active" @click="sendReset(cashier)"><KeyRound class="size-3.5" aria-hidden="true" />{{ pending === `reset-${cashier.id}` ? 'Mengirim…' : 'Kirim tautan reset via email' }}</Button>
                  <Button variant="outline" size="sm" :disabled="pending !== null || !cashier.is_active || cashier.id === currentUserId" @click="openTemporaryPassword(cashier)">Atur password sementara</Button>
                  <Button variant="outline" size="sm" :disabled="pending !== null || cashier.id === currentUserId" @click="changeStatus(cashier)">{{ cashier.is_active ? 'Nonaktifkan akun' : 'Aktifkan akun' }}</Button>
                  <Button v-if="destructiveEnabled && !cashier.is_superadmin && cashier.id !== currentUserId" variant="danger" size="md" :disabled="pending !== null || permanentDeleteForm.processing" @click="openPermanentDelete(cashier)"><Trash2 class="size-4" aria-hidden="true" />Hapus permanen</Button>
                </div>
              </li>
            </ul>
          </section>
          <p v-if="!group.stores.length" class="text-xs text-ink-muted">Owner belum memiliki toko aktif.</p>
        </div>
      </div>
      <section v-if="other_users.data.length" class="p-4 sm:p-5">
        <h2 class="text-sm font-semibold text-ink">Akun platform dan pengguna tanpa toko</h2>
        <ul class="mt-3 divide-y divide-border">
          <li v-for="user in other_users.data" :key="user.id" class="flex flex-wrap items-center justify-between gap-3 py-3">
            <div class="min-w-0"><p class="text-sm font-medium text-ink">{{ user.name }} <Badge v-if="user.is_superadmin" tone="brand">Superadmin</Badge> <Badge v-if="!user.is_active" tone="warning">Nonaktif</Badge></p><p class="break-all text-xs text-ink-muted">{{ user.email }}</p></div>
            <div class="flex flex-wrap gap-2">
              <Button variant="outline" size="sm" :disabled="pending !== null || !user.is_active" @click="sendReset(user)"><KeyRound class="size-3.5" aria-hidden="true" />{{ pending === `reset-${user.id}` ? 'Mengirim…' : 'Kirim tautan reset via email' }}</Button>
              <Button variant="outline" size="sm" :disabled="pending !== null || !user.is_active || user.id === currentUserId" @click="openTemporaryPassword(user)">Atur password sementara</Button>
              <Button variant="outline" size="sm" :disabled="pending !== null || user.id === currentUserId" @click="changeStatus(user)">{{ user.is_active ? 'Nonaktifkan akun' : 'Aktifkan akun' }}</Button>
              <Button variant="outline" size="sm" :disabled="pending !== null || user.id === currentUserId" @click="toggleSuperadmin(user)"><component :is="user.is_superadmin ? ShieldOff : ShieldCheck" class="size-3.5" aria-hidden="true" />{{ user.is_superadmin ? 'Cabut superadmin' : 'Jadikan superadmin' }}</Button>
              <Button v-if="destructiveEnabled && !user.is_superadmin && user.id !== currentUserId" variant="danger" size="md" :disabled="pending !== null || permanentDeleteForm.processing" @click="openPermanentDelete(user)"><Trash2 class="size-4" aria-hidden="true" />Hapus permanen</Button>
            </div>
          </li>
        </ul>
      </section>
      <Pagination :meta="owners" />
      <Pagination :meta="other_users" />
    </Card>

    <div v-if="permanentDeleteUser" class="fixed inset-0 z-50 flex items-end justify-center bg-black/60 p-0 sm:items-center sm:p-4" @click.self="closePermanentDelete">
      <section role="dialog" aria-modal="true" aria-labelledby="permanent-delete-heading" class="max-h-[95dvh] w-full max-w-2xl overflow-y-auto rounded-t-2xl bg-surface p-4 shadow-2xl sm:rounded-2xl sm:p-6">
        <div class="flex items-start gap-3">
          <div class="rounded-xl bg-danger/10 p-2 text-danger"><AlertTriangle class="size-5" aria-hidden="true" /></div>
          <div class="min-w-0 flex-1">
            <h2 id="permanent-delete-heading" ref="permanentDeleteHeading" tabindex="-1" class="text-lg font-semibold text-ink focus:outline-2 focus:outline-brand">Hapus akun secara permanen</h2>
            <p class="mt-1 break-all text-sm text-ink-muted">{{ permanentDeleteUser.name }} · {{ permanentDeleteUser.email }}</p>
          </div>
          <Button variant="ghost" aria-label="Tutup" :disabled="permanentDeleteForm.processing" @click="closePermanentDelete">Tutup</Button>
        </div>

        <div v-if="!destructiveEnabled" class="mt-4 rounded-xl border border-warning bg-warning/10 p-3 text-sm text-ink" role="alert">Aksi dinonaktifkan. Aktifkan <code>STORE_DESTRUCTIVE_ACTIONS_ENABLED=true</code> pada konfigurasi server lalu muat ulang halaman.</div>
        <div v-if="permanentDeleteRateLimitError" class="mt-4 rounded-xl border border-warning bg-warning/10 p-3 text-sm text-ink" role="alert">{{ permanentDeleteRateLimitError }}</div>
        <div v-if="permanentDeleteNeedsReconfirmation && permanentDeleteImpact" class="mt-4 rounded-xl border border-warning bg-warning/10 p-3 text-sm text-ink" role="alert">Dampak terbaru sudah dimuat. Tinjau ulang semua rincian, ketik ulang email dan frasa konfirmasi, lalu centang persetujuan sebelum mengirim ulang. Alasan dan referensi backup tetap tersimpan.</div>
        <div v-if="permanentDeleteLoading" class="mt-5 flex items-center gap-2 text-sm text-ink-muted"><LoaderCircle class="size-4 animate-spin" aria-hidden="true" />Menghitung dampak penghapusan…</div>
        <div v-else-if="permanentDeleteError" class="mt-4 rounded-xl border border-danger/40 bg-danger/5 p-3 text-sm text-danger" role="alert">{{ permanentDeleteError }}</div>
        <div v-else-if="permanentDeleteImpact" class="mt-4 space-y-4">
          <div v-if="permanentDeleteImpact.blocked_reason" class="rounded-xl border border-danger/40 bg-danger/5 p-3 text-sm text-danger" role="alert">Penghapusan diblokir: {{ permanentDeleteImpact.blocked_reason }}</div>
          <div class="grid gap-3 sm:grid-cols-2">
            <div class="rounded-xl border border-border p-3"><h3 class="text-sm font-semibold text-ink">Toko milik akun ({{ permanentDeleteImpact.owned_stores_count }})</h3><ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-ink-muted"><li v-for="store in permanentDeleteImpact.owned_stores" :key="store.id">{{ store.name }} (#{{ store.id }})</li><li v-if="!permanentDeleteImpact.owned_stores.length">Tidak ada</li></ul></div>
            <div class="rounded-xl border border-border p-3"><h3 class="text-sm font-semibold text-ink">Anggota eksklusif ikut terhapus ({{ permanentDeleteImpact.exclusive_members.length }})</h3><ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-ink-muted"><li v-for="member in permanentDeleteImpact.exclusive_members" :key="member.id">{{ member.name }} · {{ member.email }}</li><li v-if="!permanentDeleteImpact.exclusive_members.length">Tidak ada</li></ul></div>
            <div class="rounded-xl border border-border p-3"><h3 class="text-sm font-semibold text-ink">Anggota bersama tetap aktif ({{ permanentDeleteImpact.shared_members.length }})</h3><ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-ink-muted"><li v-for="member in permanentDeleteImpact.shared_members" :key="member.id">{{ member.name }} · {{ member.email }}</li><li v-if="!permanentDeleteImpact.shared_members.length">Tidak ada</li></ul></div>
            <div class="rounded-xl border border-border p-3"><h3 class="text-sm font-semibold text-ink">Keanggotaan toko lain ({{ permanentDeleteImpact.member_stores_count ?? permanentDeleteImpact.member_stores?.length ?? 0 }})</h3><ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-ink-muted"><li v-for="store in permanentDeleteImpact.member_stores" :key="store.id">{{ store.name }}<template v-if="store.owner_name"> · Owner {{ store.owner_name }}</template></li><li v-if="!permanentDeleteImpact.member_stores?.length">Tidak ada</li></ul></div>
          </div>
          <div class="rounded-xl border border-warning/40 bg-warning/10 p-3 text-sm text-ink"><p class="font-semibold">Data server yang akan dihapus</p><p class="mt-1">{{ formatNumber(permanentDeleteImpact.business_rows) }} baris database tenant · {{ formatNumber(permanentDeleteImpact.storage_files) }} file storage server milik toko ({{ formatBytes(permanentDeleteImpact.storage_bytes) }}) · {{ formatNumber(permanentDeleteImpact.target_avatar_files) }} file avatar.</p><p class="mt-2">Toko milik Owner dan akun staf eksklusif dapat ikut terhapus. Anggota bersama dan toko milik Owner lain tetap ada; data yang terkait akun terhapus dapat dianonimkan.</p><p class="mt-2">Penghapusan tidak dapat dibatalkan. SQLite lokal dan antrean offline di APK, cache CDN, serta backup eksternal tidak dapat dihapus dari server ini. Perangkat lama harus diperiksa terpisah sebelum sinkronisasi. Audit minimal dan referensi backup eksternal tetap dipertahankan.</p></div>

          <form class="space-y-3 border-t border-border pt-4" @submit.prevent="submitPermanentDelete">
            <p class="text-sm font-semibold text-ink">Konfirmasi berlapis</p>
            <FormField label="Ketik email akun persis" :error="permanentDeleteForm.errors.confirmation_email" required><Input v-model="permanentDeleteForm.confirmation_email" type="email" autocomplete="off" :invalid="!!permanentDeleteForm.errors.confirmation_email" /></FormField>
            <FormField :label="`Ketik HAPUS ${permanentDeleteUser.id}`" :error="permanentDeleteForm.errors.confirmation_phrase" required><Input v-model="permanentDeleteForm.confirmation_phrase" autocomplete="off" :invalid="!!permanentDeleteForm.errors.confirmation_phrase" /></FormField>
            <FormField label="Password Superadmin saat ini" :error="permanentDeleteForm.errors.password" required><div class="flex gap-2"><Input v-model="permanentDeleteForm.password" class="min-w-0 flex-1" :type="permanentDeletePasswordVisible ? 'text' : 'password'" autocomplete="current-password" :invalid="!!permanentDeleteForm.errors.password" /><Button type="button" variant="outline" :aria-label="permanentDeletePasswordVisible ? 'Sembunyikan password' : 'Tampilkan password'" @click="permanentDeletePasswordVisible = !permanentDeletePasswordVisible"><component :is="permanentDeletePasswordVisible ? EyeOff : Eye" class="size-4" aria-hidden="true" /></Button></div></FormField>
            <FormField label="Alasan penghapusan" :error="permanentDeleteForm.errors.reason" hint="Minimal 10 karakter; dicatat pada audit." required><textarea v-model="permanentDeleteForm.reason" rows="2" maxlength="500" class="w-full rounded-xl border border-border-strong bg-surface-raised p-3 text-sm text-ink focus:border-brand focus:outline-2 focus:outline-brand" :aria-invalid="!!permanentDeleteForm.errors.reason" /></FormField>
            <FormField label="Referensi backup eksternal" :error="permanentDeleteForm.errors.backup_reference" hint="Minimal 8 karakter. Backup harus dibuat di luar sistem sebelum melanjutkan." required><Input v-model="permanentDeleteForm.backup_reference" autocomplete="off" :invalid="!!permanentDeleteForm.errors.backup_reference" /></FormField>
            <p v-if="permanentDeleteForm.errors.acknowledge_irreversible" class="text-sm text-danger" role="alert">{{ permanentDeleteForm.errors.acknowledge_irreversible }}</p>
            <label class="flex min-h-11 cursor-pointer items-start gap-3 rounded-xl border border-danger/30 p-3 text-sm text-ink"><input v-model="permanentDeleteForm.acknowledge_irreversible" type="checkbox" class="mt-1 size-4 shrink-0 accent-danger" /><span>Saya memahami penghapusan permanen database dan storage server milik toko/akun yang tercantum; data APK offline, cache CDN, serta backup eksternal tetap perlu ditangani terpisah.</span></label>
            <div class="flex flex-col-reverse gap-2 border-t border-border pt-4 sm:flex-row sm:justify-end">
              <Button type="button" variant="ghost" :disabled="permanentDeleteForm.processing" @click="closePermanentDelete">Batal</Button>
              <Button type="submit" variant="danger" :disabled="!permanentDeleteCanSubmit" class="min-h-11">{{ permanentDeleteForm.processing ? 'Menghapus…' : 'Hapus akun dan data permanen' }}</Button>
            </div>
          </form>
        </div>
      </section>
    </div>
  </AdminLayout>
</template>
