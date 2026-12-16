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
const items = computed(() => visibleNavItems(cashier.value, true, employee.value))
</script>

<template>
  <nav
    class="sticky bottom-0 z-30 grid border-t border-border bg-card/95 backdrop-blur pb-[env(safe-area-inset-bottom)] md:hidden"
    :style="{ gridTemplateColumns: `repeat(${items.length}, minmax(0, 1fr))` }"
  >
    <RouterLink
      v-for="item in items"
      :key="item.to"
      :to="item.to"
      class="flex flex-col items-center justify-center gap-1 py-2.5 text-[11px] font-medium transition-colors"
      :class="
        cn(
          isNavActive(route.path, item)
            ? 'text-primary'
            : 'text-muted-foreground hover:text-foreground',
        )
      "
    >
      <component :is="item.icon" class="size-5" />
      <span>{{ item.label }}</span>
    </RouterLink>
  </nav>
</template>
