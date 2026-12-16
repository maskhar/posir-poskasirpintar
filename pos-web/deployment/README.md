# POSIR - POS Kasir Pintar — Docker DEVELOPMENT

Per 16 Desember 2026, satu aplikasi Laravel melayani Dashboard dan Kasir Web di `app.carubra.com`: Dashboard tetap di `/`, POS Kasir Web di `/kasir`, dan API Android di `/api/v1`. Ketiganya memakai autentikasi, outlet, database, serta storage Laravel yang sama. Nginx mendengarkan `127.0.0.1:37181`; PHP-FPM dan SQLite tidak dipublikasikan. Container web memakai alias Tunnel `dashboard` pada `carubra-network`; route Cloudflare tidak diubah. PHP berada di network privat stack untuk koneksi keluar Google OAuth/release metadata, tanpa alias di network tunnel. Volume `sqlite_data` menyimpan database, `app_storage` menyimpan gambar produk dan runtime storage, `app_key` menyimpan APP_KEY dengan akses PHP saja. Ketiga volume **berbeda** dari volume aplikasi lama.

Container dashboard prototype lama pada project `dev-pos-system` tetap terpisah untuk pengembangan lokal di `127.0.0.1:37180`; container tersebut bukan UI publik `app.carubra.com`. Jangan menghapus stack atau named volume lamanya sebelum kebutuhan API/media Android dipastikan dan backup diperiksa.

## Jalankan deployment saat ini

Perubahan Void, variasi wajib, dan laporan PDF masih berada pada source/image lokal. Sebelum menjalankan `up` untuk domain publik, buat backup SQLite dan storage, siapkan APK bertanda tangan produksi, lalu uji upgrade tanpa uninstall pada HP/tablet yang memiliki antrean sinkronisasi lama. Endpoint pembuatan Refund baru mengembalikan HTTP 410; aplikasi lama yang masih memakainya dapat terganggu bila backend diperbarui lebih dulu. Biarkan `REQUIRED_MODIFIERS_ENABLED=false` sampai seluruh perangkat yang dipakai mendukung variasi wajib.

Jalankan dari direktori `pos-web`:

```powershell
docker volume create carubra-pos-laravel-dev_app_key
docker compose --env-file .env --env-file 'I:\website-devops\dev-pos-system\.env.development' -f compose.yaml -f deployment/compose.cutover.yaml config --quiet
docker compose --env-file .env --env-file 'I:\website-devops\dev-pos-system\.env.development' -f compose.yaml -f deployment/compose.cutover.yaml up --build -d
curl.exe -i http://127.0.0.1:37181/up
docker compose --env-file 'I:\website-devops\dev-pos-system\.env.development' -f compose.yaml -f deployment/compose.cutover.yaml ps
```

Selalu sertakan `deployment/compose.cutover.yaml` saat membuat ulang layanan publik. Menjalankan project yang sama hanya dengan `compose.yaml` melepaskan alias `dashboard` dan memutus Tunnel.

Tes otomatis memakai image `app-test` terpisah dengan dependensi dev, `.env` dummy dari `.env.example`, dan SQLite `:memory:`; tidak membaca volume staging maupun rahasia pengguna:

```powershell
docker compose --env-file 'I:\website-devops\dev-pos-system\.env.development' --profile test build test
docker compose --env-file 'I:\website-devops\dev-pos-system\.env.development' --profile test run --rm --no-deps test
```

Volume `sqlite_data` dipasang pada `/var/lib/carubra`, bukan `database/`; migrasi dari image tetap terlihat sementara file SQLite volume yang sama tetap dipakai. Volume `app_key` dibuat eksternal agar `docker compose down -v` pun tidak menghapus kunci. **Jangan jalankan `down -v`** karena volume database/media tetap akan terhapus. Deployment menggabungkan `.env` lokal di `pos-web` untuk `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, dan `GOOGLE_REDIRECT_URI`, lalu `I:\website-devops\dev-pos-system\.env.development` untuk `PLATFORM_ADMIN_EMAIL`, `DEV_SEED_PASSWORD_SUPERADMIN`, `DEV_SEED_PASSWORD`, `CARUBRA_POS_APP_URL`, dan `PUBLIC_REGISTRATION_ENABLED` (nilai file terakhir menang jika ada variabel sama). Jangan commit atau menampilkan nilai rahasia. Registrasi publik default mati; atur `PUBLIC_REGISTRATION_ENABLED=true` hanya bila memang ingin pengunjung membuat akun dan toko sendiri. Seeder startup hanya membuat role, super admin, dan owner `owner@carubra.local` secara idempoten; password akun lama tidak ditimpa. Superadmin juga dapat membuat akun Owner + toko pertama melalui `/admin/pengguna`; Owner dapat membuat akun Kasir melalui **Pengaturan toko → Kelola anggota**. Bila seed password belum tersedia, Compose menolak startup. Jangan cetak `docker compose config` tanpa `--quiet`: hasilnya dapat memuat password.

Untuk OAuth Google, isi ketiga variabel di `.env` lokal dan daftarkan URI callback persis sama di Google Cloud Console. Compose memakai kedua `--env-file` pada perintah di atas; menghilangkan `.env` lokal akan menonaktifkan OAuth Google dalam container.

Gunakan `CARUBRA_POS_APP_URL=https://app.carubra.com` (nilai bawaan); dashboard, API Android, dan media publik berbagi origin. Gambar tersimpan di volume `app_storage`, di URL `https://app.carubra.com/storage/...`; belum ada CDN atau host terpisah `storage-node.carubra.com`. Aplikasi Android gunakan `https://app.carubra.com/api/v1`.

## Cutover dan rollback

Cutover development selesai. Container lama dan image khusus `dev-pos-system` sudah dilepas; named volumes lama `dev-pos-system_pos_dev_db` dan `dev-pos-system_pos_dev_media` tetap ada. Backup pra-cutover tersimpan lokal di `I:\website-devops\backups\carubra-pos-transition-20261202` (SQLite online backup lolos `integrity_check`, media disalin). Data lama **tidak dimigrasikan** ke skema Laravel; rollback dapat memulihkan aplikasi lama beserta volume tersebut.

Untuk rollback, hentikan container Laravel **tanpa menghapus volume**, lalu bangun ulang stack lama dari source:

```powershell
docker compose --env-file 'I:\website-devops\dev-pos-system\.env.development' -f compose.yaml -f deployment/compose.cutover.yaml down
Set-Location 'I:\website-devops\dev-pos-system'
docker compose --env-file '.env.development' up --build -d
```

Jangan `down -v`; volume baru menyimpan transaksi/akun dan volume lama menyimpan data sebelum cutover. Jangan migrasikan database Fastify lama langsung: schema dan API tidak kompatibel. Jangan ubah route Tunnel tanpa pemeriksaan terpisah.

Backup source lama terpisah: untuk SQLite Node gunakan `node:sqlite` online backup API ketika service masih aktif, lalu backup media volume; alternatif, stop service bersih dan salin database + media volume bersama. Jangan menyalin SQLite aktif biasa. Untuk Laravel baru, gunakan PHP `SQLite3::backup()` dari `/var/lib/carubra/database.sqlite` saat DB aktif, lalu backup volume `app_storage` **dan** `app_key`. APP_KEY disimpan pada volume PHP-only `app_key:/run/secrets/carubra-pos-app-key/app.key`; kehilangan kunci membuat data terenkripsi/session sebelumnya tak terbaca.

Status tetap DEVELOPMENT, belum hardening produksi. Docker memakai `APP_DEBUG=false`; registrasi publik saat ini aktif untuk development dan harus dinonaktifkan sebelum produksi kecuali pendaftaran publik memang dikehendaki. Absensi tersedia untuk Owner (pengelolaan lokasi dan laporan), Kasir, dan Karyawan (absen mandiri; Karyawan tidak mendapat akses POS). Foto selfie disimpan privat pada storage lokal dan hanya dapat diakses Owner outlet terkait melalui route terotorisasi; event absensi memerlukan koneksi backend pada rilis awal dan belum punya antrean offline. Konflik stok hasil sinkronisasi dapat ditinjau dan ditandai selesai oleh Owner, tetapi penandaan tidak otomatis mengubah stok katalog. Pembayaran campuran sekarang menyimpan alokasi tunai/QRIS/transfer/EDC; kembalian hanya mengurangi alokasi tunai dan bukti foto tetap dicatat per tender secara manual. Settlement QRIS otomatis, integrasi Xendit, dan uji pada perangkat merchant belum tersedia. Alur upload gambar web tersedia; alur penuh APK→API→media masih perlu uji perangkat. APK 0.3.26 yang tersedia lokal masih debug-signed. Sebelum produksi perlu audit pembayaran/offline-sync, uji backup/restore, validasi Google OAuth nyata, dan signing produksi.

## Aksi outlet destruktif — dinonaktifkan secara bawaan

`STORE_DESTRUCTIVE_ACTIONS_ENABLED=false` mencegah Owner dan Superadmin menjalankan Reset Laporan, Hard Reset, atau Hapus Permanen. Tombol dan endpoint hanya dapat digunakan sesudah operator mengaktifkan flag secara sadar pada environment privat Docker. **Jangan aktifkan sebelum** backup konsisten SQLite saat service masih berjalan, arsip volume `app_storage` (termasuk gambar publik dan bukti pembayaran privat), serta `app_key` dibuat dan diverifikasi; uji proses restore. Simpan referensi backup tersebut karena form memerlukannya. Aplikasi mencatat referensi yang diisikan operator, bukan memverifikasi isi backup secara otomatis.

Reset Laporan mengarsipkan ID lama dan membuat ID baru; transaksi, sesi kasir, void/refund, bukti pembayaran, dan arus kas dihapus dari outlet aktif, sedangkan produk, stok, variasi, gambar katalog, anggota, voucher, serta pengaturan dipindahkan. Perangkat Android dengan antrean lama harus sinkron dahulu; antrean yang masih memakai ID lama ditolak setelah rotasi.

Hard Reset mengarsipkan ID lama, menghapus data bisnis/media tenant, lalu membuat outlet pengganti ber-ID berbeda. Hapus Permanen membersihkan tenant tertentu; Owner hanya dapat menghapus outlet jika masih memiliki outlet aktif lain. Akun pengguna dan data toko lain tidak ikut dihapus. File yang gagal dibersihkan dicatat sebagai pembersihan tertunda dan tersedia tombol retry di panel Superadmin. Simpan backup sesuai kebijakan retensi; tindakan ini **tidak** otomatis menghapus salinan pada backup atau cache/CDN. Nonaktifkan kembali flag setelah pekerjaan operator selesai. Jangan gunakan toko nyata sebagai data uji, dan jangan pernah menjalankan `docker compose down -v`.
