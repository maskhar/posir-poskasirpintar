import type { Component } from 'vue'
import {
  Home,
  ShoppingCart,
  Package,
  Receipt,
  Wallet,
  BarChart3,
  CalendarClock,
  CalendarCheck,
  Printer,
  Settings,
} from 'lucide-vue-next'

export interface NavItem {
  to: string
  label: string
  icon: Component
  /** Cocok persis (dipakai untuk Home '/'), selain itu prefix-match. */
  exact?: boolean
  /** Tampil di BottomNav HP (5 menu utama). Semua item tampil di SideNav tablet. */
  primary?: boolean
  /** Akses kasir dengan keanggotaan outlet cloud aktif. */
  cashier?: boolean
  /** Tampil khusus role Employee. */
  employee?: boolean
}

/** Sumber tunggal item navigasi — dipakai BottomNav (HP) & SideNav (tablet). */
export const navItems: NavItem[] = [
  { to: '/', label: 'Home', icon: Home, exact: true, primary: true },
  { to: '/pos', label: 'Kasir', icon: ShoppingCart, primary: true, cashier: true },
  { to: '/products', label: 'Produk', icon: Package },
  { to: '/transactions', label: 'Transaksi', icon: Receipt, primary: true, cashier: true },
  { to: '/cashflow', label: 'Cashflow', icon: Wallet, primary: true },
  { to: '/reports', label: 'Laporan', icon: BarChart3 },
  { to: '/cashier', label: 'Sesi Kasir', icon: CalendarClock, cashier: true },
  { to: '/attendance', label: 'Absensi', icon: CalendarCheck, primary: true, cashier: true },
  { to: '/attendance/account', label: 'Akun', icon: Settings, primary: true, employee: true },
  { to: '/printer', label: 'Printer', icon: Printer, cashier: true },
  { to: '/settings', label: 'Akun', icon: Settings, primary: true },
  { to: '/connect', label: 'Akun', icon: Settings, cashier: true },
]

export const primaryNavItems = navItems.filter((i) => i.primary)

/** Tanpa keanggotaan cloud, mode lokal tetap memakai navigasi lengkap. */
export function isCloudCashier(account: { isAuthenticated: boolean; currentStore: { role: string } | null; restrictedDeviceMode: boolean }): boolean {
  return account.restrictedDeviceMode || (account.isAuthenticated && account.currentStore?.role === 'cashier')
}

export function visibleNavItems(cashier: boolean, primary = false, employee = false): NavItem[] {
  if (employee) return navItems.filter((item) => item.employee || item.to === '/attendance')
  return navItems.filter((item) => !item.employee && (cashier || item.to !== '/attendance') && (!primary || item.primary || (cashier && (item.to === '/cashier' || item.to === '/connect'))) && (cashier ? item.cashier : item.to !== '/connect'))
}

export function isNavActive(path: string, item: NavItem): boolean {
  return item.exact ? path === item.to : path.startsWith(item.to)
}
