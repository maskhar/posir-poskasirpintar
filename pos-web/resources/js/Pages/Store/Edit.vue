<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3'
import { Crown, Pencil, Plus, ReceiptText, Store as StoreIcon } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import Button from '@/Components/ui/Button.vue'
import Card from '@/Components/ui/Card.vue'
import Badge from '@/Components/ui/Badge.vue'
import FormField from '@/Components/ui/FormField.vue'
import Input from '@/Components/ui/Input.vue'
import type { SharedProps } from '@/types'

interface Member {
  id: number
  name: string
  email: string
  phone: string | null
  avatar_url: string | null
  role: string
  is_owner: boolean
  can_edit: boolean
}

const props = defineProps<{
  store: { id: number; name: string; owner_id: number; created_at: string; address?: string | null; phone?: string | null }
  members: Member[]
  can_update: boolean
}>()

const page = usePage<SharedProps>()
const outlets = page.props.auth.stores ?? []
const form = useForm({
  name: props.store.name,
  address: props.store.address ?? '',
  phone: props.store.phone ?? '',
})

const ROLE_LABELS: Record<string, string> = { owner: 'Pemilik', cashier: 'Kasir' }

function switchOutlet(id: number) {
  if (id === props.store.id) return
  // The current page owns store-scoped form state; reset it after switching
  // so fields from the previous outlet cannot be saved to this one.
  router.post(route('stores.switch', id), {}, { preserveScroll: true, preserveState: false })
}
</script>

<template>
  <AppLayout title="Pengaturan Toko">
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-border bg-surface-raised p-4">
      <div>
        <h2 class="text-sm font-semibold text-ink">Outlet yang terhubung</h2>
        <p class="mt-1 text-xs text-ink-muted">Pindah ke outlet lain, tambahkan cabang, atau atur identitas dan struk outlet aktif.</p>
      </div>
      <div class="flex flex-wrap gap-2">
        <Button v-if="can_update" as="link" :href="route('store.receipt-settings.edit')" variant="outline" class="min-h-11">
          <ReceiptText class="size-4" aria-hidden="true" /> Struk & QRIS
        </Button>
        <Button v-if="can_update" as="link" :href="route('stores.create')" variant="primary" class="min-h-11">
          <Plus class="size-4" aria-hidden="true" /> Tambah outlet
        </Button>
      </div>
    </div>
    <Card title="Daftar outlet" :description="`${outlets.length} outlet memiliki akses untuk akun ini`" class="mb-5">
      <ul class="grid gap-3 md:grid-cols-2">
        <li v-for="outlet in outlets" :key="outlet.id" class="flex min-h-16 items-center gap-3 rounded-xl border border-border p-3">
          <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-soft text-brand"><StoreIcon class="size-5" aria-hidden="true" /></span>
          <span class="min-w-0 flex-1">
            <span class="block truncate text-sm font-semibold text-ink">{{ outlet.name }}</span>
            <span class="mt-1 block text-xs text-ink-muted">{{ ROLE_LABELS[outlet.role] ?? outlet.role }}<template v-if="outlet.id === store.id"> · Outlet aktif</template></span>
          </span>
          <Button v-if="outlet.id !== store.id" variant="outline" size="sm" class="min-h-11" @click="switchOutlet(outlet.id)">Pindah</Button>
          <Badge v-else tone="brand">Aktif</Badge>
        </li>
      </ul>
      <p v-if="!outlets.length" class="text-sm text-ink-muted">Tidak ada outlet aktif di akun ini.</p>
    </Card>
    <div class="grid gap-4 lg:grid-cols-2">
      <Card title="Identitas outlet" description="Nama, alamat, dan nomor ini dapat dicetak di struk outlet.">
        <form class="space-y-4" @submit.prevent="form.put(route('store.update'))">
          <FormField label="Nama toko" required :error="form.errors.name">
            <Input v-model="form.name" :disabled="!can_update" :invalid="!!form.errors.name" />
          </FormField>
          <FormField label="Alamat outlet" :error="form.errors.address">
            <textarea v-model.trim="form.address" rows="3" :disabled="!can_update"
              class="w-full rounded-xl border border-border-strong bg-surface-raised p-3 text-sm text-ink focus:border-brand focus:outline-none disabled:opacity-60"
              placeholder="Alamat yang dicetak pada struk" />
          </FormField>
          <FormField label="Nomor telepon outlet" hint="Opsional." :error="form.errors.phone">
            <Input v-model.trim="form.phone" type="tel" autocomplete="tel" inputmode="tel" :disabled="!can_update" placeholder="08xxxxxxxxxx" />
          </FormField>

          <p v-if="!can_update" class="text-xs text-ink-subtle">
            Hanya pemilik toko yang bisa mengubah pengaturan ini.
          </p>
          <Button v-else type="submit" :disabled="form.processing">Simpan</Button>
        </form>
      </Card>

      <Card title="Anggota" :description="`${members.length} orang punya akses ke toko ini`">
        <ul class="divide-y divide-border">
          <li v-for="member in members" :key="member.id" class="flex flex-wrap items-center gap-3 py-3 first:pt-0">
            <img
              v-if="member.avatar_url"
              :src="member.avatar_url"
              :alt="member.name"
              class="size-9 shrink-0 rounded-full object-cover"
            />
            <div
              v-else
              class="flex size-9 shrink-0 items-center justify-center rounded-full bg-surface-sunken text-xs font-semibold text-ink-muted"
            >
              {{ member.name.charAt(0).toUpperCase() }}
            </div>
            <div class="min-w-0 flex-1">
              <p class="truncate text-sm font-medium text-ink">{{ member.name }}</p>
              <p class="truncate text-xs text-ink-subtle">{{ member.email }}</p>
            </div>
            <Badge :tone="member.is_owner ? 'brand' : 'neutral'">
              <Crown v-if="member.is_owner" class="size-3" />
              {{ ROLE_LABELS[member.role] ?? member.role }}
            </Badge>
            <Button
              v-if="can_update && member.can_edit"
              as="link"
              :href="route('store.members.index') + '?edit=' + member.id"
              variant="outline"
              size="sm"
              :aria-label="'Edit profil ' + member.name"
            >
              <Pencil class="size-3.5" aria-hidden="true" /> Edit
            </Button>
          </li>
        </ul>

        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-surface-sunken px-3 py-3">
          <p class="text-xs text-ink-muted">Tambahkan kasir yang akan masuk ke aplikasi POS dengan akun sendiri.</p>
          <Button
            v-if="can_update"
            as="link"
            :href="route('store.members.index')"
            variant="outline"
            size="sm"
          >
            Kelola anggota
          </Button>
        </div>
      </Card>
    </div>
  </AppLayout>
</template>
