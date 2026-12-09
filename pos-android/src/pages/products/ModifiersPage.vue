<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ArrowLeft, Check, Loader2, Pencil, Plus, Trash2 } from 'lucide-vue-next'
import AppHeader from '@/components/layout/AppHeader.vue'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { getDb, persist } from '@/db/sqlite'
import type { ModifierGroup, ModifierOption, Product, ProductModifierGroup } from '@/db/types'
import { ProductRepository } from '@/repositories/product.repo'
import { ModifierGroupRepository, ModifierOptionRepository, ProductModifierGroupRepository } from '@/repositories/modifier.repo'
import { useAccountStore } from '@/stores/account'
import { formatRupiah } from '@/lib/money'

const router = useRouter()
const account = useAccountStore()
const db = getDb()
const groupRepo = new ModifierGroupRepository(db)
const optionRepo = new ModifierOptionRepository(db)
const assignmentRepo = new ProductModifierGroupRepository(db)
const productRepo = new ProductRepository(db)
const canManage = computed(() => ['owner', 'admin'].includes(account.currentStore?.role ?? ''))
const groups = ref<ModifierGroup[]>([])
const options = ref<ModifierOption[]>([])
const products = ref<Product[]>([])
const assignments = ref<ProductModifierGroup[]>([])
const selectedGroupId = ref('')
const productId = ref('')
const groupName = ref('')
const optionName = ref('')
const optionPrice = ref('0')
const editingGroupId = ref<string | null>(null)
const editingOptionId = ref<string | null>(null)
const assignedGroupId = ref('')
const required = ref(false)
const minSelect = ref('0')
const maxSelect = ref('1')
const busy = ref(false)
const error = ref('')
const message = ref('')

async function load() {
  groups.value = await groupRepo.listActive()
  products.value = (await productRepo.listAll()).filter((product) => product.active === 1)
  if (!groups.value.some((group) => group.id === selectedGroupId.value)) selectedGroupId.value = groups.value[0]?.id ?? ''
  if (!products.value.some((product) => product.id === productId.value)) productId.value = products.value[0]?.id ?? ''
  await loadOptions()
  await loadAssignments()
}

async function loadOptions() { options.value = selectedGroupId.value ? await optionRepo.listByGroup(selectedGroupId.value) : [] }
async function loadAssignments() { assignments.value = productId.value ? await assignmentRepo.listByProduct(productId.value) : [] }

onMounted(async () => {
  if (!canManage.value) return
  await load()
})

async function saveGroup() {
  if (!groupName.value.trim() || busy.value) return
  busy.value = true; error.value = ''; message.value = ''
  try {
    if (editingGroupId.value) await groupRepo.update(editingGroupId.value, { name: groupName.value.trim() })
    else {
      const group = await groupRepo.create({ name: groupName.value.trim(), sort_order: groups.value.length, active: 1 })
      selectedGroupId.value = group.id
    }
    groupName.value = ''; editingGroupId.value = null; message.value = 'Grup variasi tersimpan.'; await load()
  } catch (cause) { error.value = cause instanceof Error ? cause.message : 'Grup variasi gagal disimpan.' }
  finally { busy.value = false }
}

function editGroup(group: ModifierGroup) { selectedGroupId.value = group.id; groupName.value = group.name; editingGroupId.value = group.id; void loadOptions() }

async function deleteGroup(group: ModifierGroup) {
  if (!confirm(`Hapus grup “${group.name}” dan semua pilihan/assignment-nya?`)) return
  busy.value = true; error.value = ''
  try {
    await db.transaction(async (tx) => {
      const gr = new ModifierGroupRepository(tx); const or = new ModifierOptionRepository(tx); const ar = new ProductModifierGroupRepository(tx)
      for (const assignment of await ar.list({ where: 'modifier_group_id = ?', params: [group.id] })) await ar.softDelete(assignment.id)
      for (const option of await or.list({ where: 'group_id = ?', params: [group.id] })) await or.softDelete(option.id)
      await gr.softDelete(group.id)
    })
    await persist(); selectedGroupId.value = ''; message.value = 'Grup variasi dihapus.'; await load()
  } catch (cause) { error.value = cause instanceof Error ? cause.message : 'Grup variasi gagal dihapus.' }
  finally { busy.value = false }
}

async function saveOption() {
  const price = Number(optionPrice.value)
  if (!selectedGroupId.value || !optionName.value.trim() || !Number.isSafeInteger(price) || price < 0 || busy.value) return
  busy.value = true; error.value = ''; message.value = ''
  try {
    if (editingOptionId.value) await optionRepo.update(editingOptionId.value, { name: optionName.value.trim(), price_delta: price })
    else await optionRepo.create({ group_id: selectedGroupId.value, name: optionName.value.trim(), price_delta: price, sort_order: options.value.length, active: 1 })
    optionName.value = ''; optionPrice.value = '0'; editingOptionId.value = null; message.value = 'Pilihan variasi tersimpan.'; await loadOptions()
  } catch (cause) { error.value = cause instanceof Error ? cause.message : 'Pilihan variasi gagal disimpan.' }
  finally { busy.value = false }
}

function editOption(option: ModifierOption) { optionName.value = option.name; optionPrice.value = String(option.price_delta); editingOptionId.value = option.id }

async function deleteOption(option: ModifierOption) {
  if (!confirm(`Hapus pilihan “${option.name}”?`)) return
  busy.value = true
  try { await optionRepo.softDelete(option.id); await loadOptions(); message.value = 'Pilihan variasi dihapus.' }
  catch (cause) { error.value = cause instanceof Error ? cause.message : 'Pilihan gagal dihapus.' }
  finally { busy.value = false }
}

async function assignGroup() {
  const min = Number(minSelect.value); const max = Number(maxSelect.value)
  if (!productId.value || !assignedGroupId.value || !Number.isInteger(min) || !Number.isInteger(max) || min < 0 || max < 1 || min > max || busy.value) return
  busy.value = true; error.value = ''; message.value = ''
  try {
    const existing = await assignmentRepo.list({ where: 'product_id = ? AND modifier_group_id = ?', params: [productId.value, assignedGroupId.value] })
    const patch = { required: required.value ? 1 : 0, min_select: min, max_select: max }
    if (existing[0]) await assignmentRepo.update(existing[0].id, patch)
    else await assignmentRepo.create({ product_id: productId.value, modifier_group_id: assignedGroupId.value, ...patch, sort_order: assignments.value.length })
    message.value = 'Variasi berhasil dipasang ke produk.'; await loadAssignments()
  } catch (cause) { error.value = cause instanceof Error ? cause.message : 'Assignment variasi gagal disimpan.' }
  finally { busy.value = false }
}

async function removeAssignment(assignment: ProductModifierGroup) {
  busy.value = true
  try { await assignmentRepo.softDelete(assignment.id); await loadAssignments(); message.value = 'Variasi dilepas dari produk.' }
  catch (cause) { error.value = cause instanceof Error ? cause.message : 'Assignment gagal dihapus.' }
  finally { busy.value = false }
}

function groupLabel(id: string) { return groups.value.find((group) => group.id === id)?.name ?? 'Grup dihapus' }
</script>

<template>
  <div class="min-h-dvh bg-background">
    <AppHeader title="Variasi Produk" back />
    <main class="mx-auto max-w-4xl space-y-5 p-4 pb-10">
      <Button variant="ghost" class="min-h-11 gap-2" @click="router.back()"><ArrowLeft class="size-4" /> Kembali</Button>
      <header><h1 class="text-2xl font-semibold">Kelola variasi</h1><p class="mt-1 text-sm text-muted-foreground">Buat grup seperti Level, lalu pasang pilihan ke produk. Perubahan disimpan lokal dan masuk antrean sinkronisasi.</p></header>
      <div v-if="!canManage" class="rounded-xl border border-destructive/40 bg-destructive/10 p-4 text-sm text-destructive">Hanya Owner/Admin yang dapat mengelola variasi produk.</div>
      <div v-if="error" class="rounded-xl border border-destructive/40 bg-destructive/10 p-3 text-sm text-destructive" role="alert">{{ error }}</div>
      <div v-if="message" class="rounded-xl border border-primary/30 bg-primary/5 p-3 text-sm" role="status">{{ message }}</div>
      <template v-if="canManage">
        <div class="grid gap-4 lg:grid-cols-2">
          <Card><CardContent class="space-y-4 p-4">
            <div><h2 class="font-semibold">Grup variasi</h2><p class="text-xs text-muted-foreground">Contoh: Level, Ukuran, Topping.</p></div>
            <div class="flex gap-2"><Input v-model="groupName" maxlength="80" placeholder="Nama grup variasi" /><Button class="min-h-11 gap-1.5" :disabled="busy || !groupName.trim()" @click="saveGroup"><Loader2 v-if="busy" class="size-4 animate-spin" /><Check v-else-if="editingGroupId" class="size-4" /><Plus v-else class="size-4" />{{ editingGroupId ? 'Simpan' : 'Tambah' }}</Button></div>
            <div v-if="groups.length" class="divide-y divide-border rounded-xl border border-border">
              <div v-for="group in groups" :key="group.id" class="flex items-center gap-2 p-3">
                <button class="min-w-0 flex-1 truncate text-left text-sm font-medium" :class="selectedGroupId === group.id ? 'text-primary' : ''" @click="selectedGroupId = group.id; void loadOptions()">{{ group.name }}</button>
                <Button variant="ghost" size="icon" :disabled="busy" aria-label="Edit grup" @click="editGroup(group)"><Pencil class="size-4" /></Button>
                <Button variant="ghost" size="icon" class="text-destructive" :disabled="busy" aria-label="Hapus grup" @click="deleteGroup(group)"><Trash2 class="size-4" /></Button>
              </div>
            </div>
            <p v-else class="rounded-lg bg-muted/50 p-3 text-sm text-muted-foreground">Belum ada grup variasi.</p>
          </CardContent></Card>

          <Card><CardContent class="space-y-4 p-4">
            <div><h2 class="font-semibold">Pilihan {{ groups.find((group) => group.id === selectedGroupId)?.name || 'variasi' }}</h2><p class="text-xs text-muted-foreground">Isi tambahan harga dalam Rupiah. Gunakan 0 bila tidak ada tambahan.</p></div>
            <div class="grid gap-2 sm:grid-cols-[1fr_130px_auto]"><Input v-model="optionName" maxlength="80" placeholder="Nama pilihan" /><Input v-model="optionPrice" type="number" min="0" step="1" aria-label="Tambahan harga" /><Button class="min-h-11 gap-1.5" :disabled="busy || !selectedGroupId || !optionName.trim()" @click="saveOption"><Loader2 v-if="busy" class="size-4 animate-spin" /><Check v-else-if="editingOptionId" class="size-4" /><Plus v-else class="size-4" />{{ editingOptionId ? 'Simpan' : 'Tambah' }}</Button></div>
            <div v-if="options.length" class="divide-y divide-border rounded-xl border border-border">
              <div v-for="option in options" :key="option.id" class="flex items-center gap-2 p-3"><div class="min-w-0 flex-1"><p class="truncate text-sm font-medium">{{ option.name }}</p><p class="text-xs text-muted-foreground">{{ option.price_delta ? `+${formatRupiah(option.price_delta)}` : 'Tanpa tambahan harga' }}</p></div><Button variant="ghost" size="icon" :disabled="busy" aria-label="Edit pilihan" @click="editOption(option)"><Pencil class="size-4" /></Button><Button variant="ghost" size="icon" class="text-destructive" :disabled="busy" aria-label="Hapus pilihan" @click="deleteOption(option)"><Trash2 class="size-4" /></Button></div>
            </div>
            <p v-else class="rounded-lg bg-muted/50 p-3 text-sm text-muted-foreground">Pilih grup lalu tambahkan pilihannya.</p>
          </CardContent></Card>
        </div>

        <Card><CardContent class="space-y-4 p-4">
          <div><h2 class="font-semibold">Pasang variasi ke produk</h2><p class="text-xs text-muted-foreground">Pelanggan/kasir memilih opsi saat transaksi. Tentukan jumlah pilihan wajib atau opsional.</p></div>
          <div class="grid gap-3 sm:grid-cols-2">
            <div class="space-y-1.5"><Label for="modifier-product">Produk</Label><select id="modifier-product" v-model="productId" class="h-11 w-full rounded-lg border border-input bg-background px-3 text-sm" @change="loadAssignments"><option v-for="product in products" :key="product.id" :value="product.id">{{ product.name }}</option></select></div>
            <div class="space-y-1.5"><Label for="modifier-group">Grup</Label><select id="modifier-group" v-model="assignedGroupId" class="h-11 w-full rounded-lg border border-input bg-background px-3 text-sm"><option value="" disabled>Pilih grup</option><option v-for="group in groups" :key="group.id" :value="group.id">{{ group.name }}</option></select></div>
          </div>
          <label class="flex items-center gap-2 text-sm"><input v-model="required" type="checkbox" class="size-4" /> Pilihan wajib diisi</label>
          <div class="grid grid-cols-2 gap-3"><div class="space-y-1.5"><Label for="modifier-min">Minimal dipilih</Label><Input id="modifier-min" v-model="minSelect" type="number" min="0" step="1" /></div><div class="space-y-1.5"><Label for="modifier-max">Maksimal dipilih</Label><Input id="modifier-max" v-model="maxSelect" type="number" min="1" step="1" /></div></div>
          <Button class="min-h-11 w-full gap-2" :disabled="busy || !productId || !assignedGroupId || !groups.some((group) => group.id === assignedGroupId)" @click="assignGroup"><Loader2 v-if="busy" class="size-4 animate-spin" /><Plus v-else class="size-4" /> Pasang ke produk</Button>
          <div v-if="assignments.length" class="space-y-2 border-t border-border pt-3"><p class="text-sm font-semibold">Variasi terpasang</p><div v-for="assignment in assignments" :key="assignment.id" class="flex items-center gap-2 rounded-lg border border-border p-3"><div class="min-w-0 flex-1"><p class="text-sm font-medium">{{ groupLabel(assignment.modifier_group_id) }}</p><p class="text-xs text-muted-foreground">{{ assignment.required ? 'Wajib' : 'Opsional' }} · {{ assignment.min_select }}–{{ assignment.max_select }} pilihan</p></div><Button variant="ghost" size="icon" class="text-destructive" :disabled="busy" aria-label="Lepas variasi" @click="removeAssignment(assignment)"><Trash2 class="size-4" /></Button></div></div>
          <p v-else class="text-xs text-muted-foreground">Belum ada variasi untuk produk ini.</p>
        </CardContent></Card>
      </template>
    </main>
  </div>
</template>
