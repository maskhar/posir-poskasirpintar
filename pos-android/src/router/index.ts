import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useAccountStore } from '@/stores/account'
import { isCloudCashier } from '@/components/layout/navItems'
import { Network } from '@capacitor/network'
import { cashierAllowedPath, employeeAllowedPath, onboardingRedirect, shouldRedirectToLocalLock } from '@/services/auth/onboardingAccess'

const routes: RouteRecordRaw[] = [
  { path: '/', name: 'home', component: () => import('@/pages/HomePage.vue') },

  // Kunci app (Phase 5) — hanya tampil bila login aktif + PIN terpasang.
  {
    path: '/lock',
    name: 'lock',
    component: () => import('@/pages/settings/LockPage.vue'),
    meta: { hideNav: true },
  },

  // Sambungkan ke cloud POSIR / sync cloud (Phase 6C)
  {
    path: '/connect',
    name: 'connect',
    component: () => import('@/pages/settings/ConnectPage.vue'),
    meta: { hideNav: true },
  },

  {
    path: '/onboarding',
    name: 'onboarding',
    component: () => import('@/pages/onboarding/OnboardingPage.vue'),
    meta: { hideNav: true },
  },
  {
    path: '/stores/select',
    name: 'store-select',
    component: () => import('@/pages/stores/StoreSelectPage.vue'),
    meta: { hideNav: true },
  },
  {
    path: '/stores/manage',
    name: 'store-manage',
    component: () => import('@/pages/stores/StoreManagePage.vue'),
    meta: { hideNav: true },
  },

  // Produk (Phase 1)
  {
    path: '/products',
    name: 'products',
    component: () => import('@/pages/products/ProductsPage.vue'),
  },
  {
    path: '/products/new',
    name: 'product-new',
    component: () => import('@/pages/products/ProductFormPage.vue'),
    meta: { hideNav: true },
  },
  {
    path: '/products/:id/edit',
    name: 'product-edit',
    component: () => import('@/pages/products/ProductFormPage.vue'),
    meta: { hideNav: true },
  },
  {
    path: '/categories',
    name: 'categories',
    component: () => import('@/pages/products/CategoriesPage.vue'),
    meta: { hideNav: true },
  },
  {
    path: '/modifiers',
    name: 'modifiers',
    component: () => import('@/pages/products/ModifiersPage.vue'),
    meta: { hideNav: true },
  },

  // POS + transaksi (Phase 2)
  { path: '/pos', name: 'pos', component: () => import('@/pages/pos/PosPage.vue'), meta: { hideNav: true } },
  {
    // Mode scan: kamera setengah layar + keranjang. hideNav supaya area
    // kamera & keranjang gak berebut ruang dengan bottom nav.
    path: '/pos/scan',
    name: 'pos-scan',
    component: () => import('@/pages/pos/ScanPage.vue'),
    meta: { hideNav: true },
  },
  {
    path: '/transactions',
    name: 'transactions',
    component: () => import('@/pages/transactions/TransactionsPage.vue'),
  },
  {
    path: '/transactions/:id',
    name: 'transaction-detail',
    component: () => import('@/pages/transactions/TransactionDetailPage.vue'),
    meta: { hideNav: true },
  },

  // Kasir (Phase 3)
  {
    path: '/cashier',
    name: 'cashier',
    component: () => import('@/pages/cashier/CashierPage.vue'),
  },

  {
    path: '/attendance',
    name: 'attendance',
    component: () => import('@/pages/attendance/AttendancePage.vue'),
  },
  {
    path: '/attendance/account',
    name: 'attendance-account',
    component: () => import('@/pages/attendance/EmployeeAccountPage.vue'),
  },

  // Cashflow (Phase 4)
  {
    path: '/cashflow',
    name: 'cashflow',
    component: () => import('@/pages/cashflow/CashflowPage.vue'),
  },
  {
    path: '/cashflow/new',
    name: 'cashflow-new',
    component: () => import('@/pages/cashflow/CashflowEntryFormPage.vue'),
    meta: { hideNav: true },
  },
  {
    path: '/cashflow/categories',
    name: 'cashflow-categories',
    component: () => import('@/pages/cashflow/CashflowCategoriesPage.vue'),
    meta: { hideNav: true },
  },
  {
    path: '/cashflow/:id/edit',
    name: 'cashflow-edit',
    component: () => import('@/pages/cashflow/CashflowEntryFormPage.vue'),
    meta: { hideNav: true },
  },

  // Laporan / analitik
  {
    path: '/reports',
    name: 'reports',
    component: () => import('@/pages/reports/ReportsPage.vue'),
  },

  // Printer & setelan
  {
    path: '/printer',
    name: 'printer',
    component: () => import('@/pages/printer/PrinterPage.vue'),
  },
  {
    path: '/settings',
    name: 'settings',
    component: () => import('@/pages/settings/SettingsPage.vue'),
  },

  { path: '/:pathMatch(.*)*', redirect: '/' },
]

export const router = createRouter({
  history: createWebHistory(),
  routes,
  scrollBehavior() {
    return { top: 0 }
  },
})

// Guard kunci lokal: kalau app terkunci, paksa ke /lock (simpan tujuan asli).
// Sebaliknya, /lock tak berguna saat tidak terkunci → lempar ke home.
router.beforeEach(async (to) => {
  const account = useAccountStore()
  // Fresh guest must authenticate. Existing cashier offline lease keeps its
  // previous narrow route access; online, it must reconnect first.
  const gate = onboardingRedirect({
    path: to.path,
    authenticated: account.isAuthenticated,
    pending: account.isOnboardingPending,
    storeSelectionRequired: account.storeSelectionRequired,
    restrictedDeviceMode: account.restrictedDeviceMode,
    recoveryRequired: account.isRecoveryRequired,
    online: account.restrictedDeviceMode && !account.isAuthenticated
      ? (await Network.getStatus()).connected
      : true,
  })
  if (gate) return { path: gate }
  const auth = useAuthStore()
  if (!account.isRecoveryRequired && shouldRedirectToLocalLock({
    locked: auth.isLocked,
    path: to.path,
    authenticated: account.isAuthenticated,
    pending: account.isOnboardingPending,
    storeSelectionRequired: account.storeSelectionRequired,
  })) {
    return {
      name: 'lock',
      query: to.fullPath !== '/' ? { redirect: to.fullPath } : undefined,
    }
  }
  if (!auth.isLocked && to.name === 'lock') {
    return { path: isCloudCashier(useAccountStore()) ? '/pos' : '/' }
  }
  // Kasir Cloud yang sudah keluar wajib login Cloud; PIN hanya membuka kunci lokal.
  if (account.restrictedDeviceMode && !account.isAuthenticated && to.path !== '/connect') {
    // Sesi yang pernah sah boleh meneruskan POS offline selama lease valid.
    // Saat online, login Cloud wajib dilakukan sebelum masuk kembali.
    if ((await Network.getStatus()).connected) return { path: '/connect' }
  }
  // UI guard berlaku juga untuk deep link; otorisasi server tetap wajib.
  // /connect diperlukan untuk sinkronisasi dan keluar dari akun kasir.
  if (isCloudCashier(account)) {
    if (!cashierAllowedPath(to.path)) {
      return { path: '/pos' }
    }
  }
  const role = account.currentStore?.role
  if (role === 'employee' && !employeeAllowedPath(to.path)) return { path: '/attendance' }
  if (to.path === '/attendance' && !['employee', 'cashier'].includes(role ?? '')) return { path: '/' }
  if (to.path === '/attendance/account' && role !== 'employee') return { path: '/' }
})
