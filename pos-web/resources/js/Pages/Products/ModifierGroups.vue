<script setup lang="ts">
import { computed, ref } from 'vue'
import { router, useForm, usePage } from '@inertiajs/vue3'
import { ArrowLeft, Pencil, Plus, Trash2 } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import Button from '@/Components/ui/Button.vue'
import Card from '@/Components/ui/Card.vue'
import Modal from '@/Components/ui/Modal.vue'
import { formatRupiah } from '@/lib/utils'
import type { SharedProps } from '@/types'

interface OptionRow { id?: string; name: string; price_delta: number; active: boolean; sort_order: number }
interface GroupRow { id: string; name: string; active: boolean; sort_order: number; options: OptionRow[] }

defineProps<{ modifierGroups: GroupRow[] }>()

const page = usePage<SharedProps>()
const canManage = computed(() => page.props.auth.user?.permissions.includes('catalog.manage') ?? false)
const editing = ref<GroupRow | null>(null)
const open = ref(false)
const confirming = ref<GroupRow | null>(null)
const form = useForm({ name: '', active: true, sort_order: 0, options: [{ name: '', price_delta: 0, active: true, sort_order: 0 }] as OptionRow[] })

function openCreate() {
  editing.value = null
  form.defaults({ name: '', active: true, sort_order: 0, options: [{ name: '', price_delta: 0, active: true, sort_order: 0 }] })
  form.reset()
  form.clearErrors()
  open.value = true
}

function openEdit(group: GroupRow) {
  editing.value = group
  form.defaults({ name: group.name, active: group.active, sort_order: group.sort_order, options: group.options.map((option) => ({ ...option })) })
  form.reset()
  form.clearErrors()
  open.value = true
}

function addOption() {
  form.options.push({ name: '', price_delta: 0, active: true, sort_order: form.options.length })
}

function submit() {
  const options = { preserveScroll: true, onSuccess: () => { open.value = false } }
  if (editing.value) {
    form.post(route('modifier-groups.update', editing.value.id), options)
    return
  }
  form.post(route('modifier-groups.store'), options)
}

function destroy() {
  if (!confirming.value) return
  router.delete(route('modifier-groups.destroy', confirming.value.id), {
    preserveScroll: true,
    onSuccess: () => { confirming.value = null },
  })
}
</script>

<template>
  <AppLayout title="Variasi Produk" subtitle="Kelompok opsi reusable untuk produk toko">
    <template #actions>
      <Button as="link" :href="route('products.index')" variant="ghost" size="sm"><ArrowLeft class="size-4" /> Produk</Button>
      <Button v-if="canManage" size="sm" @click="openCreate"><Plus class="size-4" /> Kelompok baru</Button>
    </template>

    <div class="space-y-4">
      <Card>
        <p class="text-sm text-ink-muted">Buat kelompok seperti <strong>Level pedas</strong>, lalu tambahkan pilihan pada produk. Harga tambahan dihitung per unit. Pilihan wajib tetap nonaktif sampai APK terbaru mendukungnya.</p>
      </Card>
      <Card v-for="group in modifierGroups" :key="group.id" :title="group.name" :description="group.active ? 'Aktif' : 'Nonaktif'">
        <template #actions>
          <Button v-if="canManage" variant="ghost" size="icon" :aria-label="`Ubah ${group.name}`" @click="openEdit(group)"><Pencil class="size-4" /></Button>
          <Button v-if="canManage" variant="ghost" size="icon" :aria-label="`Hapus ${group.name}`" @click="confirming = group"><Trash2 class="size-4" /></Button>
        </template>
        <ul class="divide-y divide-border text-sm">
          <li v-for="option in group.options" :key="option.id" class="flex flex-wrap justify-between gap-2 py-2 first:pt-0 last:pb-0">
            <span class="text-ink">{{ option.name }}<span v-if="!option.active" class="ml-2 text-ink-muted">(Nonaktif)</span></span>
            <span class="tabular-nums text-ink-muted">{{ option.price_delta ? `+${formatRupiah(option.price_delta)}` : 'Tanpa tambahan harga' }}</span>
          </li>
        </ul>
      </Card>
      <Card v-if="!modifierGroups.length" title="Belum ada variasi">
        <p class="text-sm text-ink-muted">Buat kelompok opsi pertama untuk ditambahkan ke produk toko.</p>
        <Button v-if="canManage" class="mt-4" size="sm" @click="openCreate">Buat kelompok opsi</Button>
      </Card>
    </div>

    <Modal v-model:open="open" :title="editing ? 'Ubah kelompok variasi' : 'Kelompok variasi baru'" size="lg">
      <form id="modifier-form" class="space-y-4" @submit.prevent="submit">
        <label class="block space-y-1 text-sm font-medium text-ink">
          <span>Nama kelompok *</span>
          <input v-model="form.name" required maxlength="120" class="h-10 w-full rounded-xl border border-border-strong bg-surface-raised px-3 text-ink focus:border-brand focus:outline-none" placeholder="Contoh: Level pedas" />
          <span v-if="form.errors.name" role="alert" class="block text-xs text-danger">{{ form.errors.name }}</span>
        </label>
        <label class="flex items-center gap-2 text-sm text-ink"><input v-model="form.active" type="checkbox" class="size-4 accent-brand" /> Kelompok aktif</label>
        <fieldset class="space-y-3">
          <legend class="text-sm font-medium text-ink">Pilihan *</legend>
          <div v-for="(option, index) in form.options" :key="option.id ?? index" class="grid gap-2 rounded-xl border border-border p-3 sm:grid-cols-[1fr_9rem_auto] sm:items-end">
            <label class="block space-y-1 text-sm text-ink">
              <span>Nama pilihan</span>
              <input v-model="option.name" required maxlength="120" class="h-10 w-full rounded-lg border border-border-strong bg-surface-raised px-3 focus:border-brand focus:outline-none" placeholder="Contoh: Pedas 1" />
              <span v-if="form.errors[`options.${index}.name` as keyof typeof form.errors]" role="alert" class="block text-xs text-danger">{{ form.errors[`options.${index}.name` as keyof typeof form.errors] }}</span>
            </label>
            <label class="block space-y-1 text-sm text-ink">
              <span>Tambahan (Rp)</span>
              <input v-model.number="option.price_delta" type="number" min="0" max="999999999" required class="h-10 w-full rounded-lg border border-border-strong bg-surface-raised px-3 focus:border-brand focus:outline-none" />
            </label>
            <Button variant="ghost" size="sm" :disabled="form.options.length <= 1" :aria-label="`Hapus pilihan ${index + 1}`" @click="form.options.splice(index, 1)"><Trash2 class="size-4" /> Hapus</Button>
            <label class="flex items-center gap-2 text-xs text-ink-muted sm:col-span-3"><input v-model="option.active" type="checkbox" class="size-4 accent-brand" /> Pilihan aktif</label>
          </div>
          <p v-if="form.errors.options" role="alert" class="text-xs text-danger">{{ form.errors.options }}</p>
          <Button variant="outline" size="sm" :disabled="form.options.length >= 50" @click="addOption"><Plus class="size-4" /> Tambah pilihan</Button>
        </fieldset>
      </form>
      <template #footer>
        <Button variant="ghost" size="sm" :disabled="form.processing" @click="open = false">Batal</Button>
        <Button type="submit" form="modifier-form" size="sm" :disabled="form.processing">{{ form.processing ? 'Menyimpan…' : 'Simpan kelompok' }}</Button>
      </template>
    </Modal>

    <Modal :open="confirming !== null" title="Hapus kelompok variasi?" @update:open="confirming = null">
      <p class="text-sm text-ink-muted">{{ confirming?.name }} akan dihapus. Lepaskan kelompok dari semua produk sebelum menghapusnya.</p>
      <template #footer>
        <Button variant="ghost" size="sm" @click="confirming = null">Batal</Button>
        <Button variant="danger" size="sm" @click="destroy">Hapus kelompok</Button>
      </template>
    </Modal>
  </AppLayout>
</template>
