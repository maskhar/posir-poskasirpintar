# POSIR - POS Kasir Pintar

POSIR adalah sistem Point of Sale untuk UMKM, kafe kecil, dan toko retail. Project ini menggabungkan aplikasi Android offline-first dengan dashboard web dan backend API untuk pengelolaan produk, transaksi, outlet, pengguna, dan laporan.

Copyright © 2026 Mas Kharisman dan Carubra Studio. Project ini berlisensi MIT; lihat [LICENSE](LICENSE). Dependency dan aset pihak ketiga dapat memiliki lisensi masing-masing.

## Komponen

| Folder | Fungsi | Teknologi utama |
| --- | --- | --- |
| [`pos-android/`](pos-android/) | Aplikasi POS Android untuk HP dan tablet; menyimpan data lokal dan mengantrekan sinkronisasi | Vue 3, TypeScript, Capacitor 8, SQLite |
| [`pos-web/`](pos-web/) | Dashboard web, backend API, autentikasi, data toko, sinkronisasi, dan penyimpanan | Laravel 13, PHP 8.4, Inertia, Vue 3, SQLite |

SQLite digunakan sebagai penyimpanan ringan secara default. Dashboard dan API bisa dijalankan di Docker; konfigurasi deployment development tersedia di [`pos-web/deployment/README.md`](pos-web/deployment/README.md).

## Fitur

- POS untuk transaksi kasir, katalog produk, kategori, stok, variasi, dan foto produk.
- Outlet/toko dengan akses Owner dan Kasir; Superadmin mengelola platform.
- Transaksi lokal offline-first dengan antrean sinkronisasi ketika koneksi pulih. Mode offline dibatasi sesuai kebijakan aplikasi dan memerlukan login serta toko yang sudah dipilih.
- Pembayaran tunai, QRIS statis, transfer, EDC, dan pembayaran campuran. QRIS dinamis melalui Xendit belum terintegrasi.
- Buka/tutup sesi kasir, ringkasan transaksi, serta struk thermal pada perangkat yang didukung.
- Dashboard transaksi dan laporan, termasuk laporan bulanan, metode pembayaran, arus kas, Void/refund tercatat, dan ekspor PDF.
- Pengaturan outlet, anggota toko, struk, dan QRIS statis.

> **Batas fitur saat ini:** role Admin/Pegawai dan absensi belum tersedia. Transaksi yang belum tersinkron tidak dianggap sebagai angka final server. Sebelum rilis publik, verifikasi alur sinkronisasi, backup/restore, konfigurasi OAuth, dan signing APK produksi.

## Menjalankan backend dan dashboard web

Prasyarat: PHP 8.4+, Composer, Node.js/npm, dan SQLite. Dari PowerShell di root project:

```powershell
Set-Location .\pos-web
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
composer install
php artisan key:generate
npm ci
npm run build
php artisan migrate --seed
php artisan serve
```

Dashboard tersedia di `http://127.0.0.1:8000`. Isi konfigurasi Google OAuth dan nilai environment lain di `.env` hanya jika fitur tersebut diperlukan. Atur kredensial Superadmin melalui environment privat sebelum menjalankan seeder; jangan gunakan atau commit password contoh.

## Menjalankan aplikasi Android

Prasyarat: Node.js/npm, Android Studio, Android SDK, dan JDK yang didukung Android Gradle Plugin.

```powershell
Set-Location .\pos-android
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
npm ci
npm run typecheck
npm run test:node
npm run cap:sync
```

Buka folder `pos-android/android` di Android Studio untuk menjalankan aplikasi pada emulator atau perangkat. `VITE_API_BASE_URL` harus menunjuk ke backend POSIR yang bisa dijangkau perangkat. Build debug untuk uji coba bukan rilis produksi; rilis produksi perlu signing key privat yang konsisten.

## Dokumentasi dan konfigurasi

- Kebutuhan dan desain produk: [`pos-android/docs/PRD.md`](pos-android/docs/PRD.md), [`pos-android/docs/DESIGN.md`](pos-android/docs/DESIGN.md).
- Arsitektur, kontrak API, dan fitur backend: [`pos-web/docs/`](pos-web/docs/).
- Panduan Android, fitur, dan riwayat versi: [`pos-android/docs/`](pos-android/docs/).
- Contoh konfigurasi: [`pos-web/.env.example`](pos-web/.env.example), [`pos-android/.env.example`](pos-android/.env.example). File `.env` aktual berisi konfigurasi lokal/rahasia dan tidak boleh dimasukkan ke Git.

## Lisensi

Kode project ini tersedia di bawah [MIT License](LICENSE), hak cipta Mas Kharisman dan Carubra Studio. Lisensi komponen dan aset pihak ketiga tetap mengikuti ketentuan masing-masing.
