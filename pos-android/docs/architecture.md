# Arsitektur — POSIR - POS Kasir Pintar

## Stack

Vue 3 + Vite + TypeScript · Tailwind v4 · shadcn-vue (reka-ui) · Pinia · vue-router ·
Capacitor 8 (Android + web dev). Storage: SQLite.

## Lapisan

```
UI (pages / components)
   └─ Pinia stores            ← state; tidak menyentuh SQL
        └─ Services            ← orkestrasi transaksi multi-repo (checkout, kasir)
             └─ Repositories   ← query domain (extends BaseRepository)
                  └─ Db (interface)  ← wrapper di sqlite.ts
                       └─ @capacitor-community/sqlite / jeep-sqlite
```

Aturan: **UI & store tidak pernah menulis SQL.** Semua lewat repository/service.

## Storage & platform

- Satu wrapper `Db` (`src/db/sqlite.ts`) — `query/run/execute/transaction`.
- **Web (dev):** `jeep-sqlite` (web component) menjalankan SQLite via WebAssembly
  (`sql.js`) dan persist ke IndexedDB. `initWebStore()` dipanggil sekali sebelum query.
  `sql-wasm.wasm` di-copy ke `public/assets/` (script `copy:wasm`).
- **Android:** SQLite native `@capacitor-community/sqlite`, tanpa bootstrap web.
- Repositori identik di dua platform — perbedaan hanya di `sqlite.ts`.

> **Penting:** `sql.js` di-pin `1.11.0` agar ABI wasm cocok dengan `jeep-sqlite@2.8`.
> Versi lebih baru (1.14) menyebabkan `LinkError` saat instantiate wasm.

## Kontrak sync (sync-ready sejak hari 1)

Tiap tabel bisnis punya: `id` (UUID v4), `created_at`, `updated_at`, `deleted_at`
(soft delete), `dirty` (1=belum push), `sync_version`, `remote_id`.

`BaseRepository.create/update/softDelete` **selalu** menulis satu baris `outbox`
(`insert|update|delete` + payload JSON) di **transaksi yang sama** dengan perubahan
datanya. `SyncEngine` membaca `outbox` untuk push dan `updated_at`/
`sync_version` untuk pull (last-write-wins). Penolakan server tetap dipertahankan
sebagai kegagalan terpantau; jangan anggap semua perubahan pasti tersinkron.

Detail uang: **INTEGER minor units** (rupiah bulat). `sale_items` menyimpan
`name_snapshot`+`price_snapshot`. `sales.number` di-prefix `device_id` agar unik offline.

**Media / gambar:** karena `outbox` menyalin seluruh row tiap write, byte gambar
**tidak** disimpan inline di row bisnis. Tabel `media` (juga SyncEntity) menyimpan
base64 + `hash` (dedup) + `remote_url`; row bisnis hanya menyimpan ref `media://<id>`.
Hasilnya: gambar sekali saja masuk outbox (saat insert media), edit produk tetap
ringan, dan transport bisa di-swap ke object storage nanti (isi `remote_url`, drop
`data`) tanpa mengubah kode domain. Lihat `src/lib/image.ts` + `stores/media.ts`.

## Autentikasi & sync

Akun POSIR Cloud memakai token Sanctum. Akun baru melewati registrasi/login,
onboarding Owner atau alur akses Kasir, lalu pemilihan outlet sebelum mengakses
fitur yang dibatasi. `account` menyimpan sesi/toko aktif; `SyncEngine` mengirim
outbox dan menarik perubahan melalui adapter HTTP. Sync hanya dimulai untuk akun
yang valid, onboarding selesai, outlet dipilih, dan tidak sedang dalam pemulihan.

SQLite tetap menjadi penyimpanan operasional lokal. Akses offline mengikuti
kebijakan perangkat yang pernah terhubung; ini bukan mode registrasi offline.
Penanganan legacy data, perpindahan outlet, dan upgrade tanpa uninstall harus
menjaga outbox serta mencegah transaksi perangkat lama terkirim ke outlet salah.

Pembayaran campuran belum menjadi release-ready sampai bentuk alokasi tender
selaras di Android, backend, laporan sesi, Void, dan uji kompatibilitas upgrade.

## Capability / plugin

`CapabilityRegistry` menyimpan kemampuan opsional. Core memanggil
`capabilities.get('printer')`; jika null, tombol cetak disembunyikan. v1 mendaftar
`WebPreviewPrinter`. Printer thermal = tambah `ThermalPrinter implements
PrinterCapability` di `capabilities/bootstrap.ts`, tanpa menyentuh core.

Kemampuan kedua: **`ScannerCapability`** (scan barcode). Implementasi terdaftar
`WebScanner` (`getUserMedia` + `<video>` inline) dipakai di web **dan** Android —
preview-nya elemen DOM biasa (`rendersBehindWebview = false`), jadi layout
"kamera setengah layar" cukup flex biasa. Engine native (mis. ML Kit) tinggal
didaftarkan sebagai implementasi lain. Detail: `docs/features/barcode-scan.md`.

## Struktur folder

Lihat README / plan. Ringkas: `src/db` (sqlite, migrations, BaseRepository),
`src/repositories`, `src/services` (auth, sync, capabilities), `src/stores`,
`src/pages`, `src/components` (ui, layout, common), `src/lib` (utils, money, uuid, datetime).

## Bootstrap (`main.ts`)

`initDb()` → `registerCapabilities()` → Pinia → `settings.load()` → router → mount.
UI hanya tampil setelah DB & setelan siap.
