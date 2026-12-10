<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { ArrowRight, Check, Store as StoreIcon } from '@lucide/vue'
import GuestLayout from '@/Layouts/GuestLayout.vue'
import Button from '@/Components/ui/Button.vue'
import type { StoreSummary } from '@/types'

const props = defineProps<{
  stores: StoreSummary[]
  currentStoreId: number | null
  canCreateStore: boolean
  creationMessage: string
}>()

// Never preselect a store: choosing remains explicit, including one-store accounts.
const selectedStoreId = ref<number | null>(null)
const selectedStore = computed(() => props.stores.find((store) => store.id === selectedStoreId.value) ?? null)
const switching = ref(false)
const selectionError = ref<string | null>(null)

function enterStore() {
  if (!selectedStore.value || switching.value) return
  switching.value = true
  selectionError.value = null
  router.post(route('stores.select.confirm', selectedStore.value.id), {}, {
    onError: (errors) => { selectionError.value = errors.store ?? 'Toko belum bisa dibuka. Muat ulang halaman dan coba lagi.' },
    onFinish: () => { switching.value = false },
  })
}
</script>

<template>
  <GuestLayout>
    <Head title="Pilih toko" />
    <div class="flex flex-1 items-start justify-center px-4 py-10 sm:items-center sm:py-14">
      <section class="w-full max-w-2xl" aria-labelledby="store-select-title">
        <div class="mb-6 flex items-start gap-4">
          <div class="grid size-12 shrink-0 place-items-center rounded-2xl bg-brand-soft text-brand">
            <StoreIcon class="size-6" aria-hidden="true" />
          </div>
          <div class="min-w-0">
            <p class="text-xs font-semibold uppercase tracking-wider text-brand">Ruang kerja</p>
            <h1 id="store-select-title" class="mt-1 text-2xl font-semibold tracking-tight text-ink">Pilih toko</h1>
            <p class="mt-2 text-sm leading-6 text-ink-muted">
              Pilih toko yang ingin dikelola. Konfirmasi ini diperlukan setiap kali kamu masuk.
            </p>
          </div>
        </div>

        <div v-if="stores.length" class="space-y-3" role="radiogroup" aria-labelledby="store-select-title">
          <label
            v-for="store in stores"
            :key="store.id"
            class="flex min-h-16 w-full cursor-pointer items-center gap-4 rounded-2xl border p-4 text-left transition focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-brand"
            :class="selectedStoreId === store.id
              ? 'border-brand bg-brand-soft'
              : 'border-border bg-surface-raised hover:bg-surface-sunken'"
          >
            <input v-model="selectedStoreId" type="radio" name="selected-store" :value="store.id" class="sr-only" @change="selectionError = null" />
            <span
              class="grid size-10 shrink-0 place-items-center rounded-xl"
              :class="selectedStoreId === store.id ? 'bg-brand text-brand-ink' : 'bg-surface-sunken text-ink-muted'"
              aria-hidden="true"
            >
              <Check v-if="selectedStoreId === store.id" class="size-5" />
              <StoreIcon v-else class="size-5" />
            </span>
            <span class="min-w-0 flex-1">
              <span class="block truncate text-sm font-semibold text-ink">{{ store.name }}</span>
              <span class="mt-1 block text-xs text-ink-muted">
                Akses {{ store.role === 'owner' ? 'Owner' : store.role }}
                <span v-if="store.id === currentStoreId"> · Terakhir dipilih</span>
              </span>
            </span>
            <span
              class="size-5 shrink-0 rounded-full border-2"
              :class="selectedStoreId === store.id ? 'border-brand bg-brand ring-2 ring-brand/20' : 'border-border-strong'"
              aria-hidden="true"
            />
          </label>

          <p v-if="selectionError" role="alert" aria-live="assertive" class="rounded-xl border border-danger/30 bg-danger/5 p-3 text-sm text-danger">
            {{ selectionError }}
          </p>

          <div class="flex flex-col-reverse gap-3 border-t border-border pt-5 sm:flex-row sm:items-center sm:justify-between">
            <Link
            v-if="canCreateStore"
              :href="route('stores.create')"
              class="inline-flex min-h-11 items-center justify-center rounded-xl px-3 text-sm font-medium text-brand hover:bg-brand-soft focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
            >
              Tambah toko
            </Link>
            <p v-else class="max-w-md text-sm leading-6 text-ink-muted" role="note">
              {{ creationMessage }}
            </p>
            <Button class="min-h-11 w-full sm:w-auto" :disabled="!selectedStore || switching" @click="enterStore">
              {{ switching ? 'Membuka toko…' : selectedStore ? `Masuk ke ${selectedStore.name}` : 'Pilih toko untuk lanjut' }}
              <ArrowRight v-if="!switching" class="size-4" aria-hidden="true" />
            </Button>
          </div>
        </div>

        <div v-else class="rounded-2xl border border-border bg-surface-raised p-6 text-center">
          <h2 class="text-base font-semibold text-ink">Belum ada toko aktif</h2>
          <p class="mt-2 text-sm leading-6 text-ink-muted">
            Buat toko baru atau minta Owner mengundang akunmu ke toko.
          </p>
          <Link
            v-if="canCreateStore"
            :href="route('stores.create')"
            class="mt-5 inline-flex min-h-11 items-center justify-center rounded-xl bg-brand px-4 text-sm font-semibold text-brand-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
          >Buat toko</Link>
        </div>
      </section>
    </div>
  </GuestLayout>
</template>
