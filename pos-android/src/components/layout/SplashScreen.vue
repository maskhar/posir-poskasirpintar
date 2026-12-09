<script setup lang="ts">
import { storeToRefs } from 'pinia'
import { useSettingsStore } from '@/stores/settings'

const settings = useSettingsStore()
const { splashBg } = storeToRefs(settings)

const BG: Record<string, string> = {
  brand: 'bg-gradient-to-b from-hero to-hero/90 text-hero-foreground',
  light: 'bg-background text-foreground',
  dark: 'bg-slate-900 text-white',
}

</script>

<template>
  <div
    class="fixed inset-0 z-50 flex flex-col items-center justify-center gap-5"
    :class="BG[splashBg] || BG.brand"
  >
    <div class="flex size-24 items-center justify-center overflow-hidden rounded-3xl shadow-lg">
      <img src="/logo-posir.svg" alt="Logo POSIR" class="size-full object-contain" />
    </div>
    <div class="text-center">
      <p class="text-xl font-bold">POSIR</p>
      <p class="mt-1 text-sm opacity-70">POS Kasir Pintar</p>
    </div>
    <div class="absolute bottom-16">
      <div
        class="size-6 animate-spin rounded-full border-2 border-current border-t-transparent opacity-60"
      />
    </div>
  </div>
</template>
