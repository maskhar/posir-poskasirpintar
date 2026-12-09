# POSIR - POS Kasir Pintar — aplikasi kasir Android offline-first

Aplikasi **kasir / Point of Sale offline-first** untuk warung & UMKM. Sesudah
login dan memilih outlet secara online, kasir dapat melayani transaksi lokal
selama batas offline 60 menit; transaksi tertunda disinkronkan saat koneksi
pulih. Fitur produk, barcode, sesi kasir, cashflow, dan struk thermal berjalan
di perangkat. QRIS statis perlu verifikasi kasir melalui aplikasi merchant.
Fork ini memakai lisensi MIT; lihat [LICENSE](LICENSE) dan pertahankan pemberitahuan
hak cipta kontributor serta lisensi dependency pihak ketiga.

APK debug POSIR dibangun secara lokal dari kode ini. Tautan release belum tersedia.
Backend pasangan: clone `pos-web` (Laravel + Sanctum); proyek sumber: [pos-android](https://github.com/karuhun-developer/pos-android) dan [pos-web](https://github.com/karuhun-developer/pos-web).

Fork berdasarkan karya kontributor proyek sumber, dengan izin pemilik untuk pengembangan dan perubahan lisensi. Hak kontributor dan lisensi dependency pihak ketiga tetap berlaku. Lihat [LICENSE](LICENSE).

- **App id:** `com.carubra.pos`
- **Backend wajib untuk login/sinkron:** clone `pos-web` — Laravel + Sanctum; bukan backend Fastify lama.
- **Status:** Phase 0–7 selesai (offline penuh + sync + build Android jalan).
  Printer thermal (ESC/POS via Bluetooth SPP & USB) sudah jalan di Android —
  lihat [Roadmap](#roadmap).

**Stack:** Vue 3 · Vite · TypeScript · Tailwind v4 · shadcn-vue (reka-ui) · Pinia ·
vue-router · **Capacitor 8** (Android + web dev) · **SQLite**
(`@capacitor-community/sqlite` native + `jeep-sqlite`/`sql.js` wasm di web).

## Jalankan (web dev)

```bash
npm install
npm run dev            # otomatis copy sql-wasm.wasm, buka http://localhost:5173
```

## Perintah

| Perintah | Fungsi |
| --- | --- |
| `npm run dev` | Dev server (web) |
| `npm run build` | Typecheck (vue-tsc) + build produksi |
| `npm run typecheck` | Cek tipe saja |
| `node scripts/smoke.mjs` | Smoke test end-to-end (butuh dev server jalan) |
| `npm run cap:sync` | Build + sync ke platform native |
| `npm run android:open` | (WSL) build + sync + buka project di Android Studio Windows |

## Build Android

```bash
npm run build && npx cap sync android   # wajib sebelum tiap build
npm run android:open                    # (WSL) buka di Android Studio Windows
```

Di Android Studio: tunggu Gradle sync, colok HP (USB debugging), **Run ▶**.
APK dengan package `com.carubra.pos` merupakan aplikasi terpisah dari package upstream; data lokal aplikasi upstream tidak ikut berpindah. Jangan hapus aplikasi upstream sebelum ekspor dan validasi data lokal. APK debug bukan rilis produksi.
Debug keystore di-commit (`android/debug.keystore`) supaya **SHA-1 konsisten** di
semua mesin — lihat [Google Sign-In](docs/features/google-signin-android.md).

## Konfigurasi (`.env`)

Salin `.env.example` → `.env`:

| Variabel | Isi |
| --- | --- |
| `VITE_API_BASE_URL` | Base URL backend POSIR; default `https://app.carubra.com/api/v1`. Pastikan domain tersebut melayani Laravel sebelum login/sinkronisasi. |
| `VITE_GOOGLE_CLIENT_ID` | **Web** OAuth Client ID (dipakai FE + `server_client_id`) |

Google Sign-In perlu OAuth Android baru untuk package `com.carubra.pos` beserta SHA-1 keystore yang benar. Lihat [panduan OAuth](docs/features/google-signin-android.md). Login dan sinkronisasi baru berfungsi bila `https://app.carubra.com/api/v1` melayani backend Laravel yang sesuai kontrak; server POS Fastify lama tidak kompatibel.

`.env` di-gitignore (berisi ID asli); hanya `.env.example` yang di-commit.

## Rilis (CI)

APK dapat di-build **otomatis** oleh GitHub Actions (`.github/workflows/release-apk.yml`)
tiap **Release** di-publish. Cara rilis:

1. Buat **Release** baru di GitHub dengan tag **`vX.Y.Z`** (semver, mis. `v1.3.0`).
2. Workflow jalan → build APK **debug-signed** → APK `posir-X.Y.Z-debug.apk`
   **otomatis terlampir** di halaman Release itu. APK ini hanya untuk uji coba;
   tidak bisa memperbarui APK produksi bertanda tangan lain tanpa uninstall.

Versi app diturunkan dari tag: `versionName = X.Y.Z`,
`versionCode = X*10000 + Y*100 + Z` (mis. `v1.3.0` → `10300`, selalu naik). Tag
bukan `vX.Y.Z` → build sengaja gagal.

Untuk login Google dan sinkronisasi pada APK hasil CI, isi **repo Secrets**
(Settings → Secrets and variables → Actions → Secrets): `VITE_GOOGLE_CLIENT_ID`
dan `VITE_API_BASE_URL`. Tanpa Google Client ID, login Google tidak tersedia;
login email tetap memerlukan backend yang dapat diakses. Transaksi offline
baru berlaku sesudah pengguna login, memilih toko, dan memiliki data lokal.

## Roadmap

| Phase | Fitur | Status |
| --- | --- | --- |
| 0 | Scaffold & fondasi (DB, outbox, layout, capability) | ✅ |
| 1 | Manajemen produk (+ foto/media) | ✅ |
| 2 | POS + Checkout (QRIS statis; Xendit/QRIS dinamis belum terintegrasi) | ✅ untuk POS dan QRIS statis |
| 3 | Buka/Tutup kasir | ✅ |
| 4 | Cashflow ledger | ✅ |
| 5 | Login lokal & PIN | ✅ |
| 6 | Kontrak API v1 + backend POSIR | ✅ |
| 6C | Integrasi FE ↔ sync (client, account, sync store, Connect) + Google native | ✅ |
| 7 | Build Android | ✅ |
| — | Export Excel `.xlsx` (Transaksi & Cashflow, filter tanggal) | ✅ |
| — | Printer thermal — layer software ESC/POS (encoder + capability + setelan) | ✅ |
| — | Printer thermal — transport native Bluetooth (SPP) & USB | ✅ |
| — | Laporan/analitik — KPI hari ini + grafik tren (ApexCharts) + export Excel | ✅ |
| — | CI: build APK otomatis saat Release + versioning dari tag | ✅ |

## Dokumentasi

- `docs/PRD.md` — kebutuhan produk & scope
- `docs/DESIGN.md` — design system (tema warna/token, breakpoint, layout responsif HP↔tablet)
- `docs/architecture.md` — arsitektur teknis (storage, sync, plugin)
- `docs/CHANGELOG.md` — riwayat per phase
- `docs/api/carubra-pos-api-v1.md` — kontrak API sync FE↔BE
- `docs/features/*.md` — spec per fitur

## Catatan

- Uang disimpan sebagai **INTEGER** rupiah (tanpa float).
- **Sync-ready sejak Phase 0:** tiap write menulis baris `outbox` di transaksi
  yang sama → aman untuk push saat online.
- `sql.js` di-pin `1.11.0` agar cocok dengan wasm `jeep-sqlite@2.8`.
- v1 DB `no-encryption`; keamanan = PIN app-level (Phase 5).
