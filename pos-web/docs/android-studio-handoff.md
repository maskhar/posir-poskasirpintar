# Handoff POSIR - POS Kasir Pintar: backend/web ↔ APK Capacitor

**Diperbarui:** 4 Desember 2026. Perubahan saat ini mencakup `pos-web` dan
`pos-android`; kedua worktree sudah berisi banyak perubahan source. Jangan reset,
menimpa, atau membersihkan perubahan lokal di salah satu repo.

APK debug `0.3.17` (`versionCode 317`, package `com.carubra.pos`) berhasil
dibangun. APK memakai sertifikat debug, bukan signer produksi, dan belum diuji
upgrade in-place pada perangkat tester. Backend/web: 280 tes dan 2.217 assertions
lulus. Android: 48 tes, typecheck, build web, dan build debug lulus. Belum deploy.
Upgrade dari APK produksi harus menunggu signer produksi yang cocok dan fixture
upgrade 0.3.8/0.3.12.

Fitur yang sudah masuk source kedua repo: onboarding Owner, pemilihan/tambah/pindah
toko, pemulihan data lokal eksplisit dengan backup dan reauth Owner, variasi
produk, checkout bersyarat sesi kasir, refund online, dan ekspor PDF. Batas
rilis saat ini: refund lintas perangkat belum muncul pada PDF; pembayaran
campuran belum memiliki alokasi nominal per metode; perubahan harga variasi saat
offline masih memerlukan rekonsiliasi; perangkat produksi dan rollout belum
diverifikasi. Lihat `features/owner-store-recovery-release-gates.md` dan
`../pos-android/docs/upgrade-recovery-0.3.15.md`.

## Alamat dan akun

- API dan gambar produk saat ini berbagi origin `https://app.carubra.com`.
  Base API: `https://app.carubra.com/api/v1`. Gambar publik tersedia melalui
  `remote_url` dengan path `/storage/media/stores/...`; nginx membaca volume
  Docker `app_storage`. Belum ada host CDN `storage-node.carubra.com`.
- `POST /auth/login` menerima `{ "email": "...", "password": "..." }` dan
  mengembalikan `{ token, user, stores }`. Simpan token secara aman. `GET /auth/me`
  memulihkan profil/toko. `stores[].id` dan `user.current_store_id` adalah
  integer server; entity sinkronisasi memakai UUID string.
- Jika `user.must_change_password=true` sesudah login, larang POS dan sync.
  Token awal hanya boleh dipakai pada `POST /api/v1/auth/password` dengan
  `current_password` (password sementara), `password` baru minimal 12 karakter,
  serta `password_confirmation`; simpan token pengganti dari respons `200` dan
  hapus token lama. Endpoint lain mengembalikan `403` dengan
  `code=password_change_required`. Jangan unggah outbox saat status ini aktif;
  setelah password diganti, sinkronkan dahulu sebelum checkout baru.
- Superadmin membuat Owner dan toko pertama lewat `/admin/pengguna`. Owner
  membuat akun Kasir dari `/toko/anggota`. Kasir login APK dengan email dan
  password akun itu; tidak boleh membuat atau mengubah produk dan keuangan
  toko. Role toko aktif saat ini hanya `owner` dan `cashier`; `admin`, `pegawai`,
  serta absensi belum ada di backend.
- Login Google APK memakai `POST /auth/google` dengan **ID token** Google,
  berbeda dari redirect OAuth web. Email token wajib terverifikasi. OAuth web
  membutuhkan ID, secret, dan redirect URI di environment Docker yang aktif.
  Deployment Docker kini memuat ketiganya dan endpoint redirect merespons 302;
  login nyata melalui akun Google masih belum diuji sampai callback diselesaikan.

## Akun lama tanpa toko aktif: alur pemulihan baru

- Setelah login/`GET /auth/me`, bila `stores: []` dan `user.current_store_id: null`,
  **jangan buka POS, jangan kirim outbox lama, dan jangan pilih ID toko arsip**.
  Login sendiri tidak membuat toko atau memulihkan akses ke toko lama.
- Jika pemilik akun ingin mulai usaha baru, klien boleh menyediakan tindakan
  **Buat toko baru kosong**, lalu memanggil `POST /api/v1/stores` dengan Bearer
  token dan JSON `{ "name": "Toko Baru", "address": "Alamat opsional" }`.
  Server mengizinkan akun aktif dengan onboarding `completed`, tanpa keanggotaan
  toko aktif, tanpa kewajiban ganti password, bukan Superadmin, **hanya saat**
  `PUBLIC_REGISTRATION_ENABLED=true`. Akun Kasir yang sudah kehilangan semua
  akses dapat menjadi Owner **toko baru miliknya sendiri**, bukan Owner toko
  lama. Kasir yang masih menjadi anggota toko aktif tetap ditolak (`403`).
- Saat berhasil, respons `201` berisi `store: { id, name, role: "owner" }` dan
  daftar `stores` baru; server mengatur `user.current_store_id` ke ID baru untuk
  alur pemulihan. Ambil ulang `GET /auth/me`, pilih ID baru, lalu tarik katalog
  sebelum checkout. Jangan pernah mengganti `store_id` pada transaksi/outbox
  milik toko lama menjadi ID baru. Jika `403` atau pendaftaran publik ditutup,
  tampilkan bantuan meminta akses Owner/Superadmin, bukan mencoba mengulang
  pembuatan toko secara otomatis.
- Jika Superadmin menghapus akun/toko permanen, backend mencabut token/sesi
  terkait dan menolak sync ke toko yang hilang. Database SQLite, antrean outbox,
  dan foto yang tersimpan di APK **tidak** ikut terhapus otomatis; sediakan
  prosedur aman untuk rekonsiliasi/retensi perangkat dan jangan unggah ulang
  data toko lama ke toko baru.

## Sinkronisasi POS Kasir

1. Untuk setiap `POST /sync/push`, sertakan `Authorization: Bearer <token>`,
   `X-Store-Id: <integer>` toko aktif, dan `X-Device-Id` stabil per perangkat.
   Header perangkat **wajib** bagi perubahan Kasir. Tetap gunakan format
   `ChangeEnvelope` dan daftar entity v1 di [kontrak API](api-contract.md).
2. Kirim sesi kasir (jika baru), `sales` berstatus `open` atau `completed`,
   snapshot `sale_items` lengkap, lalu `cashflow_entries` otomatis untuk setiap
   penjualan yang selesai. Server mengurutkan envelope Kasir dalam batch,
   tetapi referensi harus benar dan item final harus sudah tersimpan saat
   buku kas diproses. Untuk Open Bill, tombstone item lama dan kirim snapshot
   akhir sebelum buku kas; Open Bill yang belum selesai tidak memotong stok.
3. Item penjualan: `product_id` katalog, `qty > 0`, `line_total =
   price_snapshot × qty - discount`; jumlah `line_total` item aktif harus sama
   dengan `sales.subtotal`, dan `subtotal - discount + tax = total`.
   Buku kas penjualan: `op=insert`, `source=sale`, `source_ref=sales.id`,
   `direction=debit`, `amount=sales.total`, `occurred_at=sales.sold_at`,
   `session_id=sales.session_id`, `note="Penjualan {sales.number}"`.
   Kategori Penjualan lokal APK tidak harus cocok dengan ID kategori server;
   backend mengganti dengan kategori sistem server atau `null`.
4. Kasir mengurangi stok **SQLite lokal** pada transaksi checkout, tetapi tidak
   menandai produk `dirty` dan tidak membuat outbox `products` akibat penjualan.
   Setelah buku kas diterima, server memotong stok dari item aktif sekali saja.
   Tarik `products` lewat `/sync/pull` untuk stok otoritatif; jangan memotong
   ulang saat menerapkan hasil pull. Penjualan offline dari banyak perangkat
   boleh membuat stok server negatif. Owner melihat peringatan dan koreksi
   stok fisik secara manual.
5. Jika produk telah dihapus, hilang, atau ternyata milik toko lain ketika
   penjualan offline tersinkron, server **tetap menyimpan transaksi**. Tidak
   memotong stok produk lain; Owner melihat item pada `/rekonsiliasi-stok`,
   lalu menandai penyelesaian dengan catatan. Penandaan tidak mengubah stok.
6. Backend mengisi `created_by_user_id` dari token, mengikat mutasi berikutnya
   ke akun dan perangkat asal. Pengiriman ulang envelope **dengan ID dan isi
   identik** di-ACK tanpa memotong stok dua kali. Jangan menggunakan kembali
   ID envelope yang sama untuk payload baru. Baca `acked[]` dan `rejected[]`
   satu per satu; bila item/buku kas ditolak, simpan penjualan dan outbox lokal
   untuk pemulihan. Outbox `products` lama dari Kasir mungkin ditolak dengan
   `forbidden_entity`; jangan menimpa stok server dengan snapshot lokal.
7. Tutup sesi hanya setelah transaksi sesi tersinkron. Backend menghitung
   `expected_cash = opening_cash + penjualan tunai selesai + kas manual masuk
   - kas manual keluar` dari baris yang telah diterima; `difference` harus sama
   dengan `counted_cash - expected_cash`. Nilai uang fisik dihitung Kasir.
   Penjualan offline yang belum tersinkron dan rincian porsi tunai pembayaran
   campuran belum masuk perhitungan backend—uji dan selaraskan sebelum rilis.

## Perubahan Android pada handoff sebelumnya (riwayat)

Ini hasil **inspeksi read-only diff**, bukan perubahan APK yang dikerjakan pada
giliran web ini. Verifikasi ulang karena Android Studio dapat mengubahnya kapan saja:

- `src/repositories/product.repo.ts`: `setLocalSaleStock()` menulis stok lokal
  tanpa outbox/timestamp produk. `src/services/{saleCompletion,checkout,openBill}.service.ts`
  memakai opsi `syncProductStock` untuk membedakan Kasir cloud dan mode lokal.
- `src/repositories/outbox.repo.ts`: urutan pending memakai `created_at`, lalu
  `rowid` agar timestamp yang sama tidak mengubah urutan.
- `src/stores/sales.ts`: checkout Kasir cloud memilih stok lokal tanpa outbox
  produk. `src/stores/account.ts`: mode perangkat Kasir terbatas, mencegah
  pergantian akun/toko dengan outbox belum selesai, dan me-reset cursor kas
  saat Owner masuk kembali setelah Kasir.
- Banyak berkas UI dan proyek Gradle/printer Android juga memiliki diff lokal;
  perubahan itu **bukan** bagian dari deploy web ini. Jangan reset atau salin
  ulang proyek Android tanpa meninjau kerja Android Studio.

## Uji bersama sebelum APK dirilis

Uji login Owner dan Kasir nyata; cabang yang berbeda; pemutusan jaringan,
retry respons HTTP hilang, Open Bill yang ditahan dan selesai sebelum sync,
dua Kasir menjual stok terakhir bersamaan, produk terhapus sewaktu offline,
tutup sesi sebelum/sesudah sync, hasil cetak, serta URL gambar produk pada
tablet dan ponsel. Batas offline satu jam dan aturan produk berstok dua yang
tidak boleh dijual saat offline adalah kebutuhan produk terdahulu; **backend
tidak menegakkannya**. Agent Android Studio harus menguji serta menerapkan
aturan UI/perangkat itu tanpa menghapus sisa stok server. Rincian untuk APK:

- Saat offline, stok tersisa `<= 2` harus tampak sebagai "Stok habis untuk
  transaksi offline" dan produknya tidak dapat di-checkout. Simpan stok
  sebenarnya; setelah koneksi pulih dan `/sync/pull` berhasil, jika stok server
  masih `2`, izinkan maksimal dua unit dijual online setelah validasi ulang.
  Koneksi tanpa pull berhasil belum cukup untuk membuka produk.
- Setelah 60 menit sejak sinkronisasi online berhasil terakhir, blokir
  checkout baru hingga sinkronisasi berhasil lagi; jangan hapus antrean
  transaksi sebelumnya. Pemilik produk menyetujui perilaku **blokir**, bukan
  peringatan. Pastikan jam perangkat mundur, restart, dan sesi lama tidak
  membuat batasnya dapat dilewati.
- Bukti pembayaran sudah punya API dan halaman review Owner. APK boleh mengambil
  foto bukti untuk `qris`, `transfer`, atau `edc`. Foto/pesan grup bukan bukti
  settlement; kasir/Owner perlu melihat dana pada aplikasi merchant. Status
  `verified` di dashboard adalah catatan Owner bahwa pengecekan manual itu
  dilakukan, bukan verifikasi otomatis bank.
- Kasir dapat membagikan foto dari perangkat melalui fitur berbagi Android ke
  grup operasional bila prosedur toko memerlukannya; jangan otomatis mengirim
  ke grup atau menjadikan pesan grup sebagai status pembayaran. Foto dari ponsel
  Owner dapat dipakai untuk konfirmasi manual. API unggah saat ini hanya menerima
  Kasir yang membuat transaksi dari perangkat asal, bukan unggahan akun Owner
  dari ponsel lain; alur bantuan unggah Owner perlu dirancang terpisah.
- Urutan APK wajib: simpan bukti secara privat di antrean lokal dan tautkan ke
  UUID `saleId` + metode + nominal + `merchant_reference` opsional; push transaksi
  dan item; tunggu ACK penjualan serta `cashflow_entries` terkait; baru unggah
  bukti sebagai multipart ke
  `POST /api/v1/sales/{saleId}/payment-evidence` dengan bearer token,
  `X-Store-Id`, `X-Device-Id` stabil, `photo`, `payment_method`, `amount`,
  `merchant_reference` opsional, dan `idempotency_key` UUID. Nominal API harus
  sama dengan `sales.total`. V1 hanya dukung satu metode penuh (`qris`, `transfer`,
  atau `edc`), bukan pembayaran campuran.
- HTTP `201` berarti upload pertama tersimpan dengan status `pending`; response
  memuat `id`, `sale_id`, `status`, `payment_method`, `amount`,
  `merchant_reference`, `created_at`. Retry setelah timeout dengan kunci,
  foto, sale, device, dan metadata identik menghasilkan HTTP `200` dan record
  yang sama. Kunci sama dengan isi berbeda menghasilkan `409` dan wajib
  ditangani eksplisit—jangan menimpa atau membuat retry berbeda diam-diam.
- Belum ada endpoint API untuk Kasir membaca perubahan status pemeriksaan Owner.
  APK boleh menyimpan status `pending` dari respons upload, tetapi tidak boleh
  mengklaim foto sudah `verified` atau dana sudah diterima tanpa sumber status
  baru yang terautorisasi.
- **Jangan hapus foto lokal/outbox** pada timeout, error jaringan, penolakan
  upload, atau penolakan sync sale/cashflow. Jika sale belum ter-ACK, tahan foto
  yang tertaut UUID sale dan coba upload hanya sesudah sale serta cashflow
  diterima. Hapus antrean lokal hanya setelah response upload `201` atau `200`
  cocok dengan sale/bukti yang sama dan kebijakan retensi perangkat mengizinkan.
  Bila bukti ditolak oleh Owner, backend menyimpan keputusan final; APK tidak
  boleh menganggap pembayaran terbatalkan atau upload ulang mengganti bukti.
- Owner toko meninjau bukti di halaman `/bukti-pembayaran`, memeriksa foto privat
  lewat `/bukti-pembayaran/{evidenceId}/foto`, lalu mengirim keputusan melalui
  `POST /bukti-pembayaran/{evidenceId}/periksa` dengan `decision=verified` atau
  `rejected`, catatan 5–2000 karakter, dan konfirmasi. Hanya Owner toko aktif;
  status `pending` hanya dapat diputuskan satu kali. Simpan status tampilan dan
  jangan menyimpulkan status settlement hanya dari foto.

## Instruksi implementasi untuk agent Android Studio

Repo Android sudah berisi banyak diff lokal dan untracked files dari Android
Studio; audit terakhir melihat branch `master` satu commit di depan upstream.
Agent wajib mulai dengan `git status --short --branch` dan membaca diff pada
file yang akan disentuh. Jangan reset, checkout, clean, menyalin ulang repo,
menghapus file, atau menimpa perubahan lokal. Pertahankan desain POS, printer,
branding, dan perubahan kerja pengguna yang sudah ada.

Target awal (sesuaikan setelah membaca source terbaru, karena Android Studio
mungkin sudah mengubahnya):

- Gate stok dan semua jalur checkout: `src/pages/pos/PosPage.vue`,
  `src/services/saleCompletion.service.ts`, `src/services/checkout.service.ts`,
  `src/services/openBill.service.ts`, `src/repositories/product.repo.ts`, dan
  `src/stores/sales.ts`. Tegakkan aturan di service/transaksi, bukan hanya
  sembunyikan tombol di UI; berlaku juga saat Open Bill diselesaikan.
- Waktu sinkronisasi: `src/stores/sync.ts`, `src/services/sync/SyncEngine.ts`,
  `src/repositories/syncState.repo.ts`, `src/db/migrations.ts`, dan
  `src/db/types.ts`. Timestamp `lastSyncedAt` yang hanya di memori tidak cukup;
  persist status sinkronisasi penuh secara device-local. Jangan blokir proses
  retry/push outbox saat gate checkout aktif.
- Permintaan multipart: `src/services/api/client.ts`. Tambah jalur unggah yang
  tetap mengirim Bearer, `X-Store-Id`, dan `X-Device-Id`, tetapi tidak menyetel
  `Content-Type: application/json` atau boundary multipart secara manual.
- UI pembayaran dan antrean bukti: `src/components/pos/PaymentDialog.vue`,
  `src/pages/pos/PosPage.vue`, `src/db/migrations.ts`, `src/db/types.ts`, serta
  repository baru/yang sudah ada untuk bukti lokal. Jangan memakai generic
  `media` entity/outbox produk untuk foto pembayaran.
- Alur akun/session: `src/pages/settings/ConnectPage.vue`,
  `src/stores/account.ts`, `src/router/index.ts`, dan `src/App.vue`. Bedakan
  login cloud dari PIN lokal. Permintaan produk: Kasir cloud login sebelum
  membuka POS; sesi yang sebelumnya sudah sah boleh dipakai offline dalam
  batas kebijakan, tetapi PIN lokal tidak boleh menggantikan login cloud.
  Periksa dahulu cara mode POS lokal lama dipakai sebelum mengubah aksesnya;
  jangan menghapus data lokal atau mengunci akun secara mendadak.

Urutan implementasi: cek diff lokal; tulis tes; buat gate stok/time di service;
buat penyimpanan bukti lokal tahan restart; sinkronkan sale dan cashflow lebih
dulu; unggah multipart sesudah keduanya di-ACK; tampilkan status/galat yang dapat
dipulihkan; jalankan tes, type-check, dan build debug. Laporkan file berubah,
tes, hasil build, dan pekerjaan tertunda. Jangan menimpa atau membuang antrean
sale/outbox/foto saat galat, conflict, timeout, atau upload `409`.

Acceptance tests minimum:

1. Offline + stok terakhir `2` (dan `1`): UI menyebut stok tidak tersedia untuk
   transaksi offline; checkout normal dan penyelesaian Open Bill ditolak tanpa
   mengurangi dua unit di cache. Online tanpa pull sukses tetap ditolak; setelah
   pull otoritatif yang masih menunjukkan `2`, maksimal dua unit dapat dijual.
2. Batas waktu persis 60 menit memblokir checkout baru; transaksi sync yang
   tertunda tetap dapat di-push. Atur jam mundur atau reboot agar tidak
   memperpanjang masa offline—jika usia sync tidak dapat dipercaya, minta sync.
3. Bukti sale tetap lokal sebelum sale dan cashflow di-ACK. Upload sukses `201`
   menandai antrean selesai; retry identik memakai idempotency key tetap dan
   menerima `200`; key sama dengan foto/metadata berbeda (`409`) mempertahankan
   foto dan menampilkan pemulihan yang jelas.
4. Tolak gambar format salah/lebih dari 4 MiB, metode tidak cocok, nominal bukan
   `sale.total`, perangkat/toko salah, sale belum tersinkron, dan akun bukan
   Kasir pemilik sale. Uji unggah `qris`, `transfer`, dan `edc`; jangan klaim
   pembayaran campuran didukung.
5. Owner dapat membagikan foto secara eksplisit lewat Android share sheet bila
   dibutuhkan SOP toko; aplikasi tidak mengirim otomatis ke grup dan tidak
   menyamakan pesan grup/foto dengan settlement.

Rujukan detail: [aturan stok Kasir](features/cashier-stock-sync.md),
[autentikasi](features/authentication-google.md),
[RBAC](features/rbac-stores.md), dan [kontrak API](api-contract.md).
