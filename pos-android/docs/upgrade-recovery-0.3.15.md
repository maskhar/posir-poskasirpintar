# Pemulihan upgrade 0.3.8/0.3.12 — target rilis 0.3.17

**Status (4 Desember 2026):** APK debug 0.3.17 (`versionCode 317`) berhasil dibangun dan diverifikasi: package `com.carubra.pos`, min SDK 24, target SDK 36, ukuran 33,713,124 byte, sertifikat debug SHA-256 `319ffc59b1b82d77cf1466b4d56fed81d362b725c781f9f4ddb88369e011dcc3`. Tes Node 48/48, typecheck, build web, dan `git diff --check` lulus. Pengujian upgrade nyata dari 0.3.8/0.3.12 pada fixture/perangkat tester, screenshot, dan verifikasi backup lengkap masih tertunda. APK ini memakai debug keystore, bukan signer produksi; jangan dipakai sebagai update in-place untuk APK production sebelum fingerprint signer yang cocok tersedia. Package `com.carubra.pos` dikonfirmasi pemilik proyek. Jangan menyatakan update kompatibel hanya berdasar package/version: Android juga mensyaratkan signer yang sama.

## Gejala dan penyebab yang dapat ditelusuri

Pemilik perangkat melihat layar login setelah upgrade, tetapi upaya masuk menampilkan kurang lebih “Selesaikan sinkronisasi dulu”. Login dan sinkronisasi adalah dua tahap berbeda:

1. `account.load()` membaca `account_previous_store_id`, `account_previous_user_id`, atau `account_store_id` lama dari tabel `settings` walaupun token kosong (`src/stores/account.ts`). Logout atau respons API `401` menghapus sesi, **bukan** penanda asal data dan **bukan** outbox. Source kini juga menginspeksi `sync_state`: bila ada riwayat sync tetapi akun/toko asal hilang sementara data bisnis/outbox masih ada, asal ditandai `unknown_source`.
2. `withLogin()` meminta token kepada backend lalu menjalankan `applyAuth()` sebelum menyimpan token baru. Jadi kredensial bisa **diterima server**, tetapi UI tetap menampilkan kegagalan login karena pemeriksaan data lokal sesudah respons auth.
3. Sebelum perbaikan, `applyAuth()` dapat menolak perpindahan akun/toko atau perubahan mode Kasir ke Owner ketika outbox belum beres. `countUnresolved()` menghitung `pending` **dan** `failed`; `recoverMissingDirty()` juga dapat membuat antrean `pending` dari row `dirty` yang sebelumnya tak punya envelope. Antrean bukti bayar yang belum `uploaded` kini turut diperiksa.
4. Penolakan sebelum token tersimpan dapat membuat perangkat logout tidak mampu mengirim outbox. Implementasi terbaru menyimpan sesi **pemulihan terbatas** untuk konflik identitas/toko atau asal tidak diketahui; outlet tidak diaktifkan dan sinkronisasi ditahan. Jika akun dan toko asal sama, login diterima dan sinkronisasi dapat dilanjutkan. Jika ID asal hilang namun `sync_state` membuktikan perangkat pernah sync, source tidak menganggap data sebagai setup lokal baru dan tidak meng-attach otomatis ke akun/toko baru. Ini tidak membuktikan semua data rilis lama telah dipulihkan pada perangkat nyata.

Pesan tepat dan cabang yang terjadi masih perlu dibuktikan per perangkat. `applyAuth()` mempunyai beberapa pesan berbeda:

| Kondisi lokal dan respons server | Gejala | Penanganan aman |
| --- | --- | --- |
| Akun sama, toko aktif sama, role tidak berganti | Normalnya login boleh walaupun ada pending outbox. | Jika tetap tertolak, cari respons API, identitas store/user, dan kesalahan penyimpanan token; jangan menyimpulkan outbox sebagai penyebab tunggal. |
| ID toko sebelumnya ada, respons auth tidak memberi toko aktif | Sesi pemulihan `store_unavailable`; outlet tidak aktif. | Jangan lampirkan outbox toko lama ke toko baru. |
| Akun lain di toko sama dengan outbox atau bukti bayar tertunda | Sesi pemulihan `different_account`; outlet tidak aktif. | Tahan pengiriman atas identitas baru; minta akun asal sinkron bila masih tersedia, atau backup dan rekonsiliasi. |
| ID akun/toko asal kosong, tetapi ada `sync_state` dan data bisnis/antrean | Sesi pemulihan `unknown_source`; tidak ada auto-attach. | Lakukan review/support dan rekonsiliasi terkontrol; source IDs yang hilang tidak dapat dipulihkan otomatis dari cursor saja. |
| Akun **sama** dipromosikan Kasir ke Owner/Superadmin pada toko **sama** | Login diperbolehkan meskipun flag mode Kasir lama tersimpan; cursor pull keuangan diulang. | Tetap uji izin backend dan kesesuaian identitas transaksi lama. Akun berbeda tidak boleh mewarisi antrean. |
| ID toko yang diterima berbeda dari ID lokal, dengan antrean tertunda | Sesi pemulihan `different_account`; outlet tidak aktif. | Pertahankan SQLite dan penanda asal; tinjau toko lama, antrean, dan data server sebelum transisi. |

**Migrasi database bukan reset:** `src/db/sqlite.ts` tetap membuka `carubra_pos` dengan `DB_VERSION=1`; `src/db/migrations.ts` menjalankan migrasi baru satu per satu dalam transaksi. Rilis 0.3.8 umumnya perlu migrasi v7 untuk membuat `payment_evidence_queue`; 0.3.12 seharusnya sudah memiliki v7. Jika bootstrap/migrasi gagal, halaman menampilkan **“Gagal memuat aplikasi” sebelum login**, bukan pesan antrean. File APK 0.3.8/0.3.12 aktual tidak tersedia di checkout ini; verifikasi metadata dan snapshot database sebelum menyatakan jalur upgrade terbukti.

## Perilaku source saat ini dan batas keselamatan data

- Jangan uninstall aplikasi lama, hapus data aplikasi, ubah ID toko lokal, hapus outbox, atau paksa `dirty=0`. Perubahan itu dapat menghilangkan transaksi yang belum terkirim. `resetLocalBusinessData()` menghapus tabel bisnis, outbox, dan cursor sync saat transisi toko; jangan panggil sebagai jalan keluar dari kegagalan login.
- Pisahkan **autentikasi berhasil** dari **otorisasi mengaktifkan toko/sinkronisasi**. Simpan hasil login secara aman atau jadikan sesi pemulihan terbatas ketika terjadi konflik; jangan menyatakan password salah jika server sudah menerimanya.
- Penanda akun/toko sebelumnya disimpan di `settings`; sesi pemulihan mencatat `account_recovery_reason` (`different_account` / `store_unavailable` / `owner_required` / `unknown_source` / `incomplete_transition`) dan memelihara penanda asal tersebut saat logout. `incomplete_transition` muncul jika aplikasi terhenti saat menyimpan token dan metadata sesi; mode ini tidak mengaktifkan toko. Riwayat `sync_state` dipakai sebagai bukti pernah sync jika ID toko asal kosong, tetapi cursor tidak mengungkap tenant asal. Jika ID akun maupun toko hilang sementara ada data bisnis/outbox, source menahan auto-attach walaupun cursor kosong: data legacy tidak boleh dianggap first attach hanya karena akun baru berperan Owner. Ini **bukan** metadata asal per baris outbox atau backup lengkap. ID perangkat dan provenance perubahan lama yang ambigu masih perlu diaudit; jangan menebak asal dari akun yang baru login.
- Jika akun dan toko respons backend sama dengan asal lokal, login diizinkan; ketika server memilih toko default lain, toko asal tetap dipilih selama antrean tertunda dan akses toko asal masih ada. Perubahan mode Kasir→Owner akun dan toko sama tidak lagi ditolak hanya karena flag lama; cursor kategori/entri keuangan diulang, sementara izin backend dan identitas transaksi lama tetap perlu diuji.
- Jika akun/toko tidak cocok atau source tidak diketahui, autentikasi dapat masuk **mode pemulihan** tetapi POS/toko baru dan sync outbox lama tetap terkunci. Sediakan pilihan masuk kembali sebagai akun asal, ekspor/backup lengkap, serta bantuan rekonsiliasi oleh Owner/admin. Source kini menolak auto-attach pada kasus `unknown_source`; jangan mengunggah transaksi lama ke ID toko baru, dan jangan membuat toko baru otomatis. Fitur backup SQLite/outbox lengkap belum dibuktikan tersedia di APK produksi.
- Jika akun/toko asal sudah dihapus atau diarsip, beri tahu bahwa server menolak sinkronisasi lama. Pertahankan data lokal; minta review dan jalur rekonsiliasi yang diaudit, bukan retry tak terbatas atau purge otomatis.
- UI pemulihan hanya mengizinkan halaman `/connect` dan menahan sync serta POS. Periksa isi layar terhadap tiap alasan pemulihan dan hitungan `pending`/`failed` pada APK nyata; jangan mengklaim foto/tangkapan layar telah diverifikasi. Jangan tampilkan token, password, atau isi transaksi pribadi pada log dukungan.

## Kondisi UI pemulihan untuk diuji

1. **Login tanpa konflik:** akun dan toko cocok; sinkronisasi normal; jumlah outbox turun hanya setelah ACK yang valid.
2. **Login berhasil, data lokal menunggu:** akun/toko berbeda atau `unknown_source`; hanya `/connect` tersedia, jangan hapus DB atau kirim outbox. Ekspor/backup SQLite lengkap belum terverifikasi tersedia di APK produksi.
3. **Toko tidak tersedia:** tampilkan alasan `403`/`404` secara spesifik, jangan aktifkan POS untuk toko lama atau mengirim antrean ke toko pengganti.
4. **Kredensial lama kedaluwarsa:** `401` menghapus sesi, bukan DB/outbox; pertahankan penanda akun/toko asal dan sediakan cara masuk kembali sebagai akun sama.
5. **Kirim gagal:** tampilkan `pending`, `failed`, status HTTP, dan tindakan retry aman setelah masalah backend selesai. Retry tidak boleh mengganti ID akun/toko asal atau menghapus entri.

## Diagnostik manual per perangkat

Lakukan pembacaan dan backup pada perangkat **sebelum** operasi yang mengubah data. Gunakan hanya saluran dukungan privat; jangan meminta password, token, foto bukti, atau data pelanggan.

- Catat APK lama dan baru yang dipasang, `versionName`, `versionCode`, package, signer, serta apakah update benar-benar di tempat tanpa uninstall. Target perubahan berikutnya adalah `0.3.17`/`317`; cek nilai build aktual dan certificate fingerprint APK rilis. Source repo saja bukan bukti signer cocok. Jangan memakai debug keystore sebagai signer rilis produksi.
- Catat waktu kejadian, metode login, URL API efektif yang tersimpan pada perangkat, pesan persis di layar, serta apakah login sempat mendapat respons `200` sebelum UI menolak sesi. Nilai `account_base_url` lama dapat mengalahkan URL bawaan APK baru.
- Dari **salinan database yang sudah diamankan**, bandingkan `schema_migrations`, hitungan produk/transaksi, hitungan outbox menurut `entity`, `op`, `status`, dan `last_error`, row `dirty` tanpa outbox, ID akun/toko sebelumnya, serta ID akun/toko yang dikembalikan `/auth/login` atau `/auth/me`. Redaksi identitas dan transaksi sebelum berbagi hasil.
- Cek `GET /api/v1/health` dan log server pada waktu yang sama; bedakan `401` token, `403` akun/toko/onboarding, `422` kredensial/validasi, `429` login, dan `500` push. Tidak perlu menjalankan operasi hapus atau reset server untuk diagnostik.
- Backup harus mencakup **SQLite dan outbox**, bukan hanya ekspor katalog/struk. Jika mekanisme backup aman belum tersedia di APK produksi, tahan perubahan perangkat dan kembangkan ekspor yang dapat diverifikasi dahulu. Jangan berasumsi Android Studio dapat membaca data aplikasi produksi tanpa akses/debug yang sesuai.

## Matriks tes wajib sebelum rilis pengganti

Gunakan salinan fixture 0.3.8 dan 0.3.12, minimal dengan transaksi offline, kategori, row `dirty`, dan outbox `pending`/`failed`. Uji upgrade di tempat pada perangkat/emulator dengan **package, signer, dan `versionCode` yang benar-benar meningkat**; tidak cukup hanya menjalankan APK baru pada database kosong.

| Skenario upgrade | Hasil minimum |
| --- | --- |
| Tiap versi lama, akun/toko sama, tanpa atau dengan pending outbox | Migrasi selesai, jumlah transaksi/produk sama sebelum ACK; login tidak terhalang karena pending miliknya; sync hanya menuju toko asal. |
| Layar logout namun penanda akun/toko lama + pending masih ada | Login akun asal tersedia; data tetap terlihat/terekspor; tidak ada instruksi mustahil “sync sebelum login”. |
| ID akun/toko asal hilang, `sync_state` ada dan data/outbox tertinggal | Recovery `unknown_source`; tidak ada auto-attach atau upload ke akun baru. |
| Akun lain pada toko sama; toko berbeda | Mode pemulihan dengan outbox dikarantina; tidak ada pengiriman atau penghapusan lintas identitas. |
| Akun sama pada toko sama dipromosikan Kasir→Owner/Superadmin | Login berhasil meski antrean tertunda; cursor keuangan diulang; sync hanya atas toko/identitas asal yang sah. |
| Antrean bukti bayar belum `uploaded` meskipun outbox kosong | Perpindahan identitas/toko ditahan; login akun dan toko asal tetap mungkin. |
| Toko lama diarsip/dihapus, akun dinonaktifkan, onboarding pending, token kedaluwarsa | Status berbeda dan tindakan pemulihan jelas; data lokal utuh; tidak ada sync otomatis ke toko pengganti. |
| URL API lama tersimpan, jaringan putus, server `429`/`500` | Login/sync melaporkan penyebab nyata; retry tertunda atau terkendali; outbox tidak hilang. |
| Bootstrap v7 gagal lalu aplikasi dibuka kembali | Migrasi tetap dapat dilanjutkan/diulang; database dan outbox tidak dihapus. |

Tes harus membandingkan hitungan dan contoh ID transaksi lokal sebelum/sesudah upgrade, status outbox sebelum/sesudah ACK, serta bukti server menerima tiap sale tepat sekali. Jangan menguji skenario migrasi dengan menghapus akun/toko produksi.

## Masalah backend terpisah: tombstone kategori

Satu log server menunjukkan `500 SQLSTATE[23000] NOT NULL constraint failed: cashflow_categories.name` ketika server menerima hapus kategori yang belum dikenalnya. Kontrak API membolehkan payload delete `{id, deleted_at}`; sebelumnya `pos-web/app/Actions/Sync/ApplyChange.php::applyDelete()` membuat row tombstone tanpa `name`, sedangkan schema mewajibkannya. Perbaikan tombstone sudah dibuat di source backend; tes runtime/replay dari fixture lama dan verifikasi deployment masih tertunda. Ini **bug backend terpisah**, bukan bukti migrasi SQLite 0.3.15 gagal; jangan memaksa APK mengirim `name` sebagai workaround tanpa revisi kontrak.

## Referensi implementasi

- `src/stores/account.ts`: pemuatan penanda lama, login dan `applyAuth`, guard transisi, `clearSession`.
- `src/repositories/outbox.repo.ts`: antrean unresolved dan pemulihan row `dirty`.
- `src/db/migrations.ts`, `src/db/sqlite.ts`, `src/db/reset.ts`: migrasi dan penghapusan lokal saat pindah toko.
- `src/services/sync/SyncEngine.ts`: push sebelum pull dan retry siklus.
- `../pos-web/app/Actions/Sync/ApplyChange.php`: penanganan tombstone kategori di backend; validasi runtime masih diperlukan.
