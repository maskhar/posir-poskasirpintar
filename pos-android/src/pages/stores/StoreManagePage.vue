<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ArrowLeft, Building2, Loader2, Pencil, Plus, Save, ShieldAlert } from 'lucide-vue-next'
import AppHeader from '@/components/layout/AppHeader.vue'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { useAccountStore } from '@/stores/account'
import { mayCreateStore, mayEditStore } from '@/services/stores/storePermissions'

const account = useAccountStore()
const router = useRouter()
const canCreateOutlet = computed(() => mayCreateStore(account.stores, account.currentStore?.role ?? null))
const name = ref('')
const address = ref('')
const phone = ref('')
const editingId = ref<string | null>(null)
const editName = ref('')
const editAddress = ref('')
const editPhone = ref('')
const busy = ref(false)
const message = ref('')
const error = ref('')

function beginEdit(store: { id: string | number; name: string; address?: string | null; phone?: string | null }) {
  editingId.value = String(store.id)
  editName.value = store.name
  editAddress.value = store.address ?? ''
  editPhone.value = store.phone ?? ''
  message.value = ''
  error.value = ''
}

async function saveStore(id: string) {
  if (!editName.value.trim() || busy.value) return
  busy.value = true
  error.value = ''
  try {
    if (!(await account.updateStoreInfo(id, {
      name: editName.value.trim(),
      address: editAddress.value.trim() || null,
      phone: editPhone.value.trim() || null,
    }))) throw new Error(account.error || 'Informasi outlet gagal diperbarui.')
    editingId.value = null
    message.value = 'Informasi outlet berhasil diperbarui.'
  } catch (cause) { error.value = cause instanceof Error ? cause.message : 'Informasi outlet gagal diperbarui.' }
  finally { busy.value = false }
}

async function addStore() {
  if (!name.value.trim() || busy.value) return
  busy.value = true
  error.value = ''
  message.value = ''
  try {
    if (!(await account.createStore(name.value.trim(), address.value.trim(), phone.value.trim()))) throw new Error(account.error || 'Outlet baru gagal dibuat.')
    await router.replace('/stores/select')
  } catch (cause) { error.value = cause instanceof Error ? cause.message : 'Outlet baru gagal dibuat.' }
  finally { busy.value = false }
}
</script>

<template>
  <div class="min-h-dvh bg-background">
    <AppHeader title="Daftar Outlet" />
    <main class="mx-auto max-w-2xl space-y-5 p-4 pb-10">
      <Button variant="ghost" class="min-h-11 gap-2" @click="router.back()"><ArrowLeft class="size-4" /> Kembali</Button>
      <div class="space-y-1"><h1 class="text-2xl font-semibold">Kelola outlet</h1><p class="text-sm text-muted-foreground">Outlet terikat ke akun Owner. Perubahan tersimpan di server.</p></div>
      <div v-if="!canCreateOutlet" class="flex gap-2 rounded-xl border border-destructive/40 bg-destructive/10 p-4 text-sm text-destructive" role="alert"><ShieldAlert class="size-5 shrink-0" />Akun ini tidak memiliki outlet Owner. Minta Owner mengelola outlet atau tambahkan akses Owner terlebih dahulu.</div>
      <div v-if="message" class="rounded-xl border border-success/40 bg-success/10 p-3 text-sm" role="status">{{ message }}</div>
      <div v-if="error || account.error" class="rounded-xl border border-destructive/40 bg-destructive/10 p-3 text-sm text-destructive" role="alert">{{ error || account.error }}</div>

      <section class="space-y-3" aria-labelledby="outlet-list-title">
        <h2 id="outlet-list-title" class="text-sm font-semibold">Outlet terdaftar</h2>
        <Card v-for="store in account.stores" :key="String(store.id)">
          <CardContent class="space-y-3 p-4">
            <div class="flex items-start gap-3">
              <div class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary"><Building2 class="size-5" /></div>
              <div class="min-w-0 flex-1">
                <template v-if="editingId === String(store.id)">
                  <Label :for="`outlet-${store.id}`">Nama outlet <span aria-hidden="true" class="text-destructive">*</span></Label>
                  <Input :id="`outlet-${store.id}`" v-model="editName" maxlength="255" required aria-required="true" class="mt-1" />
                  <div class="mt-3 space-y-1.5">
                    <Label :for="`outlet-address-${store.id}`">Alamat outlet</Label>
                    <textarea :id="`outlet-address-${store.id}`" v-model="editAddress" rows="3" maxlength="500" autocomplete="street-address" class="w-full rounded-lg border border-input bg-background p-3 text-base text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring" />
                  </div>
                  <div class="mt-3 space-y-1.5">
                    <Label :for="`outlet-phone-${store.id}`">Nomor telepon outlet</Label>
                    <Input :id="`outlet-phone-${store.id}`" v-model="editPhone" maxlength="24" type="tel" inputmode="tel" autocomplete="tel" />
                  </div>
                </template>
                <template v-else>
                  <p class="font-semibold">{{ store.name }}</p>
                  <p class="text-xs capitalize text-muted-foreground">{{ store.role }} · ID {{ store.id }}</p>
                  <p v-if="store.address" class="mt-1 text-sm text-muted-foreground">{{ store.address }}</p>
                  <p v-if="store.phone" class="text-sm text-muted-foreground">{{ store.phone }}</p>
                </template>
              </div>
              <Button v-if="mayEditStore(store.role) && editingId !== String(store.id)" variant="outline" size="sm" class="min-h-12 gap-1.5" :disabled="busy" @click="beginEdit(store)"><Pencil class="size-4" /> Edit</Button>
            </div>
            <div v-if="editingId === String(store.id)" class="grid grid-cols-2 gap-2">
              <Button variant="outline" class="min-h-11" :disabled="busy" @click="editingId = null">Batal</Button>
              <Button class="min-h-11 gap-2" :disabled="busy || !editName.trim()" @click="saveStore(String(store.id))"><Loader2 v-if="busy" class="size-4 animate-spin" /><Save v-else class="size-4" /> Simpan</Button>
            </div>
          </CardContent>
        </Card>
      </section>

      <section v-if="canCreateOutlet" class="space-y-3" aria-labelledby="add-outlet-title">
        <div><h2 id="add-outlet-title" class="text-sm font-semibold">Tambah outlet</h2><p class="text-xs text-muted-foreground">Setelah dibuat, pilih outlet baru untuk mulai bekerja di dalamnya.</p></div>
        <Card><CardContent class="space-y-3 p-4">
          <div class="space-y-1.5"><Label for="new-outlet-name">Nama outlet <span aria-hidden="true" class="text-destructive">*</span></Label><Input id="new-outlet-name" v-model="name" maxlength="255" required aria-required="true" placeholder="Contoh: Cabang Dago" /></div>
          <div class="space-y-1.5"><Label for="new-outlet-address">Alamat</Label><textarea id="new-outlet-address" v-model="address" rows="3" maxlength="500" autocomplete="street-address" class="w-full rounded-lg border border-input bg-background p-3 text-base text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring" placeholder="Alamat outlet" /></div>
          <div class="space-y-1.5"><Label for="new-outlet-phone">Nomor telepon</Label><Input id="new-outlet-phone" v-model="phone" maxlength="24" type="tel" inputmode="tel" autocomplete="tel" placeholder="Nomor outlet" /></div>
          <Button class="min-h-12 w-full gap-2" :disabled="busy || !name.trim()" @click="addStore"><Loader2 v-if="busy" class="size-4 animate-spin" /><Plus v-else class="size-4" /> Buat outlet</Button>
        </CardContent></Card>
      </section>
    </main>
  </div>
</template>
