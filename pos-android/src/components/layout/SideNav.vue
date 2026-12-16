<script setup lang="ts">
import { RouterLink, useRoute } from 'vue-router'
import { cn } from '@/lib/utils'
import { computed } from 'vue'
import { useAccountStore } from '@/stores/account'
import { visibleNavItems, isCloudCashier, isNavActive } from './navItems'

const route = useRoute()
const account = useAccountStore()
const cashier = computed(() => isCloudCashier(account))
const employee = computed(() => account.isAuthenticated && account.currentStore?.role === 'employee')
const items = computed(() => visibleNavItems(cashier.value, false, employee.value))
const homePath = computed(() => employee.value ? '/attendance' : cashier.value ? '/pos' : '/')
</script>

<template>
  <aside
    class="hidden w-64 shrink-0 flex-col border-r border-border bg-card md:flex"
  >
    <!-- Profil toko -->
    <RouterLink
      :to="homePath"
      class="flex items-center gap-3 border-b border-border px-4 py-4 pt-[max(1rem,env(safe-area-inset-top))]"
    >
      <div class="flex size-10 items-center justify-center overflow-hidden rounded-xl">
        <img src="/logo-posir.svg" alt="Logo POSIR" class="size-full object-contain" />
      </div>
      <div class="min-w-0">
        <p class="truncate text-sm font-bold leading-tight">POSIR</p>
        <p class="truncate text-xs text-muted-foreground">POS Kasir Pintar</p>
      </div>
    </RouterLink>

    <!-- Menu -->
    <nav class="no-scrollbar flex-1 space-y-1 overflow-y-auto p-3">
      <RouterLink
        v-for="item in items"
        :key="item.to"
        :to="item.to"
        class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm transition-colors"
        :class="
          cn(
            isNavActive(route.path, item)
              ? 'bg-primary/10 font-semibold text-primary'
              : 'text-muted-foreground hover:bg-accent hover:text-foreground',
          )
        "
      >
        <component :is="item.icon" class="size-5 shrink-0" />
        <span class="truncate">{{ item.label }}</span>
      </RouterLink>
    </nav>
  </aside>
</template>
