<script setup lang="ts">
import { computed, ref } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import { Check, ChevronsUpDown, Plus, Store as StoreIcon } from '@lucide/vue'
import type { SharedProps } from '@/types'

const page = usePage<SharedProps>()
const open = ref(false)

const stores = computed(() => page.props.auth.stores ?? [])
const current = computed(() => page.props.auth.current_store)
const canCreateStore = computed(() => stores.value.some((store) => store.role === 'owner'))

function pick(id: number) {
  open.value = false
  if (id === current.value?.id) return
  // Switching outlet changes every store-scoped form on the current page.
  // Force a fresh page state so an old outlet's unsaved QRIS/receipt values
  // cannot be submitted under the newly selected outlet.
  router.post(route('stores.switch', id), {}, { preserveScroll: true, preserveState: false })
}
</script>

<template>
  <div class="relative">
    <button
      type="button"
      class="flex w-full items-center gap-2 rounded-xl border border-border bg-surface-raised px-3 py-2
             text-left text-sm transition hover:bg-surface-sunken focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
      aria-haspopup="menu"
      :aria-expanded="open"
      aria-controls="available-stores"
      @click="open = !open"
      @keydown.esc="open = false"
    >
      <StoreIcon class="size-4 shrink-0 text-ink-muted" />
      <span class="min-w-0 flex-1 truncate font-medium text-ink">
        {{ current?.name ?? 'Pilih toko' }}
      </span>
      <ChevronsUpDown class="size-4 shrink-0 text-ink-subtle" />
    </button>

    <div v-if="open" class="fixed inset-0 z-10" @click="open = false" />

    <ul
      v-if="open"
      id="available-stores"
      role="menu"
      class="absolute z-20 mt-1 w-full overflow-hidden rounded-xl border border-border
             bg-surface-raised py-1 shadow-lg"
      @keydown.esc="open = false"
    >
      <li v-for="store in stores" :key="store.id" role="none">
        <button
          type="button"
          role="menuitem"
          :aria-current="store.id === current?.id ? 'true' : undefined"
          class="flex min-h-11 w-full items-center gap-2 px-3 py-2 text-left text-sm transition hover:bg-surface-sunken focus-visible:outline-2 focus-visible:outline-inset focus-visible:outline-brand"
          @click="pick(store.id)"
        >
          <Check
            class="size-4 shrink-0"
            :class="store.id === current?.id ? 'text-brand' : 'text-transparent'"
          />
          <span class="min-w-0 flex-1 truncate text-ink">{{ store.name }}</span>
          <span class="shrink-0 text-xs text-ink-subtle">{{ store.role }}</span>
        </button>
      </li>
      <li v-if="canCreateStore" class="mt-1 border-t border-border pt-1" role="none">
        <Link
          :href="route('stores.create')"
          role="menuitem"
          class="flex min-h-11 items-center gap-2 px-3 text-left text-sm font-medium text-brand transition hover:bg-brand-soft focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
          @click="open = false"
        >
          <Plus class="size-4 shrink-0" aria-hidden="true" /> Tambah toko
        </Link>
      </li>
    </ul>
  </div>
</template>
