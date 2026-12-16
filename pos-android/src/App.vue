<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import BottomNav from '@/components/layout/BottomNav.vue'
import SideNav from '@/components/layout/SideNav.vue'
import SplashScreen from '@/components/layout/SplashScreen.vue'
import { useSettingsStore } from '@/stores/settings'
import { useHardwareBack } from '@/composables/useHardwareBack'

const route = useRoute()
// Bottom nav (HP): hanya di halaman utama. Sidebar (tablet): selalu, kecuali layar kunci.
const showNav = computed(() => !route.meta.hideNav)
const showSideNav = computed(() => route.name !== 'pos' && !['lock', 'connect', 'onboarding'].includes(String(route.name)))
const showChrome = computed(() => route.name !== 'pos')

// Tombol back hardware Android: mundur/keluar dengan benar (bukan langsung nutup app).
const { showExitHint } = useHardwareBack()

// Splash in-app: tampil sebentar saat boot bila diaktifkan (default OFF).
const settings = useSettingsStore()
const showSplash = ref(settings.splashEnabled)
const bottomChrome = ref<HTMLElement | null>(null)
let chromeResizeObserver: ResizeObserver | null = null

function syncChromeHeight() {
  const height = bottomChrome.value?.getBoundingClientRect().height ?? 0
  document.documentElement.style.setProperty('--app-bottom-chrome-height', `${height}px`)
}

onMounted(() => {
  if (showSplash.value) setTimeout(() => (showSplash.value = false), 1500)
  syncChromeHeight()
  if (bottomChrome.value) {
    chromeResizeObserver = new ResizeObserver(syncChromeHeight)
    chromeResizeObserver.observe(bottomChrome.value)
  }
})

onUnmounted(() => {
  chromeResizeObserver?.disconnect()
  document.documentElement.style.removeProperty('--app-bottom-chrome-height')
})
</script>

<template>
  <!-- Shell responsif: sidebar kiri di tablet/desktop (≥md), bottom-nav di HP -->
  <div class="flex h-full w-full overflow-hidden bg-background sm:h-screen">
    <SideNav v-if="showSideNav" />
    <div class="flex min-w-0 flex-1 flex-col overflow-hidden">
      <main class="no-scrollbar flex-1 overflow-y-auto">
        <RouterView v-slot="{ Component }">
          <component :is="Component" />
        </RouterView>
      </main>
      <div v-if="showChrome" ref="bottomChrome" class="shrink-0">
        <BottomNav v-if="showNav" />
        <footer class="border-t border-border bg-card px-4 py-3 text-center text-xs text-muted-foreground">
          Dibuat oleh <span class="font-semibold text-foreground">Carubra Studio</span> ·
          <a href="https://carubra.com" target="_blank" rel="noopener noreferrer" class="font-semibold text-primary underline-offset-4 hover:underline">carubra.com</a>
        </footer>
      </div>
    </div>
  </div>

  <Transition name="splash">
    <SplashScreen v-if="showSplash" />
  </Transition>

  <!-- Hint "tekan sekali lagi untuk keluar" (back di Home) -->
  <Transition name="hint">
    <div
      v-if="showExitHint"
      class="pointer-events-none fixed inset-x-0 bottom-6 z-50 flex justify-center px-4"
    >
      <div class="rounded-full bg-foreground/90 px-4 py-2 text-xs font-medium text-background shadow-lg">
        Tekan sekali lagi untuk keluar
      </div>
    </div>
  </Transition>
</template>

<style>
.splash-leave-active {
  transition: opacity 0.4s ease;
}
.splash-leave-to {
  opacity: 0;
}
.hint-enter-active,
.hint-leave-active {
  transition: opacity 0.25s ease;
}
.hint-enter-from,
.hint-leave-to {
  opacity: 0;
}
</style>
