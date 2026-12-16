# Changelog

Format mengikuti [Keep a Changelog](https://keepachangelog.com/) & [SemVer](https://semver.org/).
Tiap phase = satu rilis minor.

## [0.4.1]

### Fixed — Navigasi Akun karyawan
- Tab Akun karyawan kini membuka halaman akun; role Karyawan diprioritaskan sebelum pembatasan perangkat Kasir pada router.
- Footer versi tetap mengikuti `package.json`; target `versionName=0.4.1`, `versionCode=401`.
- APK debug dibuat untuk QA; belum diuji pada perangkat dan bukan APK produksi bertanda tangan.

## [0.4.0]

### Added — Absensi karyawan dan kasir
- Role Employee hanya mendapat menu Absensi dan Akun; Kasir mendapat menu Absensi tanpa mengubah akses POS.
- Check-in/check-out wajib online, selfie diambil dari kamera depan (tanpa galeri), dan lokasi dicatat bersama akurasi perangkat.
- Status verifikasi lokasi dari server ditampilkan agar lokasi di luar radius atau kurang akurat tidak dianggap valid.
- Footer versi mengikuti `package.json`; target `versionName=0.4.0`, `versionCode=400`.
- Build APK belum dijalankan; rilis produksi memerlukan keystore produksi yang cocok dan uji perangkat.

## [0.3.40]

### Added — POS layar penuh dan kalkulasi checkout outlet
- POS dibuka tanpa navigasi samping/bawah; riwayat sesi tetap terpisah di menu Kasir.
- Diskon checkout mendukung nominal/persentase dan voucher outlet; diskon diterapkan sebelum pajak.
- PPN/PB1, pembulatan, metode pembayaran, dan voucher memakai pengaturan outlet tersinkron serta cache terpisah per outlet.
- Snapshot transaksi menyimpan jenis/nilai diskon, voucher, pajak, dan pembulatan untuk sinkronisasi serta laporan.
- Metode pembayaran POS hanya menampilkan metode yang diaktifkan untuk outlet.
- Build target: `versionName=0.3.40`, `versionCode=340`; APK debug dibangun di `output/apk/posir-v0.3.40-checkout-settings-debug.apk`.
- APK debug belum diuji pada perangkat; rilis produksi tetap membutuhkan keystore produksi yang cocok.

## [0.3.39]

### Added — Validasi dan identitas sesi buka kasir
- Modal awal menerima nominal rupiah bulat nonnegatif; nominal kosong dihitung Rp0 dan perlu konfirmasi sebelum sesi dibuat.
- Owner wajib mencatat nama kasir yang sedang bertugas saat membuka sesi.
- Akun Kasir memakai nama akun login secara otomatis; backend menetapkan identitas ini dari akun terautentikasi.
- Build debug target: `versionName=0.3.39`, `versionCode=339`; bukan APK rilis bertanda tangan produksi.

## [0.3.38]

### Fixed — Sinkronisasi otomatis dan aman saat berpindah akun/outlet
- Sinkronisasi otomatis setelah checkout, saat koneksi pulih, ketika aplikasi kembali aktif, dan berkala selama aplikasi berjalan.
- Antrean lama dimigrasikan dengan ID outlet asal hanya jika metadata perangkat konsisten; asal yang tidak diketahui/bertentangan ditahan tanpa menghapus transaksi.
- Logout mencoba mengirim antrean outlet aktif sebelum melepas sesi; jika masih gagal, sesi dan data lokal dipertahankan.
- Login ulang Owner dengan antrean yang diketahui otomatis membuka outlet asal agar sinkronisasi berlanjut sebelum pindah outlet.
- Cache outlet hanya dibersihkan setelah outlet asal diketahui, pernah tersinkron, dan antrean transaksi serta bukti pembayaran kosong; asal metadata yang bertentangan dikarantina.
- Perpindahan dari layar pilih outlet mencoba sinkronisasi outlet asal terlebih dahulu. Antrean tidak pernah dialihkan ke outlet tujuan.
- Backend menerima sinkronisasi incremental hanya dengan `sourceStoreId`; APK lama perlu diperbarui ke 0.3.38+ sebelum backend menerapkan kontrak wajib ini.
- Build debug target: `versionName=0.3.38`, `versionCode=338`; bukan APK rilis bertanda tangan produksi.

## [0.3.37]

### Fixed — Rincian laporan di fallback perangkat
- Void pada rincian harian memakai tanggal Void aktual agar konsisten dengan laporan cloud.
- Arus kas fallback tetap menghitung seluruh rentang laporan, walaupun hari ini belum memiliki kas masuk.
- Build debug target: `versionName=0.3.37`, `versionCode=337`; bukan APK rilis bertanda tangan produksi.

## [0.3.36]

### Added — Ringkasan laporan bulanan lintas perangkat
- Laporan Bulan ini, pemilih bulan sebelumnya/berikutnya, dan rentang tanggal khusus.
- KPI penjualan bersih, total penjualan, refund tercatat, transaksi Void, serta arus kas terpisah.
- Angka cloud memakai laporan outlet tersinkron; transaksi lokal tertunda ditampilkan terpisah agar tidak tercampur atau terhitung ganda.
- PDF laporan bulanan memuat ringkasan, rincian harian, metode pembayaran, arus kas, zona waktu, dan status transaksi lokal tertunda.
- Build debug target: `versionName=0.3.36`, `versionCode=336`; bukan APK rilis bertanda tangan produksi.

## [0.3.35]

### Fixed — Profil toko tersinkron antarperangkat
- Nama outlet, nama pemilik, dan logo toko dibaca/disimpan melalui API per outlet; profil cloud diperbarui saat login atau berpindah outlet.
- Logo lokal lama hanya diunggah satu kali oleh Owner jika backend menandai profil logo belum pernah disetel. Penghapusan logo tersimpan sebagai tombstone agar salinan lokal lama tidak hidup kembali.
- Kasir dapat melihat profil, tetapi hanya Owner yang dapat mengubahnya. Kegagalan koneksi mempertahankan cache lokal tanpa menimpa profil cloud.
- Build debug: `versionName=0.3.35`, `versionCode=335`; bukan APK rilis bertanda tangan produksi.

## [0.3.34]

### Fixed — Label versi aplikasi mengikuti versi build
- Footer Setelan membaca versi build dari `package.json`; di APK Android, nilai metadata native menjadi sumber tampilan utama.
- Fallback `versionName` Gradle mengikuti `package.json`; versi code Android dinaikkan ke `334`.
- Build debug: `versionName=0.3.34`, `versionCode=334`; bukan APK rilis bertanda tangan produksi.

## [0.3.33]

### Fixed — Pemulihan data setelah pergantian akun
- Pratinjau impor Owner membedakan baris yang identik dengan data di toko tujuan dari konflik yang berbeda; baris identik dilewati tanpa menimpa data server.
- Konflik yang nilainya berbeda, data yang tidak lengkap, dan ID milik toko lain tetap menahan impor. Data perangkat dan antrean akun kasir tidak dihapus atau dikirim sebagai Owner.
- Layar pemulihan menampilkan jumlah baris identik yang akan dilewati; impor tetap memerlukan verifikasi Owner dan konfirmasi toko tujuan.
- Build debug: `versionName=0.3.33`, `versionCode=333`; bukan APK rilis bertanda tangan produksi.

## [0.3.32]

### Fixed — Sinkronisasi ledger transaksi lama dan hasil simpan setelan
- Snapshot variasi `sale_items` dikirim ke backend sebagai array API, bukan string JSON dari SQLite; hasil pull kembali diserialisasi sebagai JSON text lokal.
- Backend memproses format snapshot lama secara aman agar ledger kas transaksi yang sudah tersimpan dapat disinkronkan tanpa mengubah nilai transaksi.
- Percobaan ulang ledger kas gagal kini membentuk ulang payload dari satu baris lokal valid saat diminta; antrean lain dan data transaksi tetap dipertahankan.
- Pengaturan struk/QRIS web memberi status simpan sukses/gagal yang terlihat dan mempertahankan input saat validasi atau koneksi gagal.
- Build debug: `versionName=0.3.32`, `versionCode=332`; bukan APK rilis bertanda tangan produksi.

## [0.3.31]

### Fixed — Pemulihan antrean kas dan sinkronisasi struk Owner/Kasir
- Percobaan ulang memperbaiki timestamp payload arus kas lama hanya dari baris lokal yang valid dan tanpa perubahan antrean lain; data transaksi tidak dihapus atau dibuat ulang.
- Pengaturan struk dan QRIS outlet dimuat ulang untuk Kasir saat akun/outlet berubah. Status sinkronisasi kini jelas dan punya tombol muat ulang; pairing printer serta lebar kertas tetap per perangkat.
- Layar pemulihan memperlihatkan contoh ID bentrok dan menjelaskan bahwa konflik menahan impor tanpa menimpa data server. Login Google yang dibatalkan kini dijelaskan sebagai pembatalan, bukan kegagalan akun.
- Build debug: `versionName=0.3.31`, `versionCode=331`; bukan APK rilis bertanda tangan produksi.

## [0.3.30]

### Fixed — Detail transaksi Void tidak lagi menampilkan layar kosong
- Timestamp Void dari SQLite (epoch milidetik/detik) dan API (ISO) kini diformat dengan aman; nilai waktu yang rusak menampilkan fallback, bukan merusak render seluruh halaman.
- Build debug: `versionName=0.3.30`, `versionCode=330`; bukan APK rilis bertanda tangan produksi.

## [0.3.29]

### Fixed — Gambar struk, laporan sesi, Void, dan jumlah variasi
- URL logo/QRIS struk mendapat versi cache agar APK memuat gambar baru; backend memberi CORS untuk media publik dari Android WebView.
- Ringkasan sesi kasir menerima bucket pembayaran `other` yang dikirim backend; laporan tetap memvalidasi angka dan metode tak dikenal.
- Detail transaksi menyediakan tombol sinkronisasi sebelum Void. Void menunggu ACK untuk transaksi dan perubahan item/kas/produk yang memang ada; transaksi lama tanpa baris kas lokal tidak lagi terkunci terus.
- Dialog variasi memiliki stepper jumlah dan total harga; batas stok dan validasi variasi tetap berlaku.
- Build debug: `versionName=0.3.29`, `versionCode=329`; bukan APK rilis bertanda tangan produksi.

## [0.3.28]

### Changed — Akses akun, pindah outlet, dan logout
- Menu Akun menampilkan jalan pintas ke pemilihan outlet yang tetap memakai konfirmasi dan pengaman sinkronisasi; perubahan lokal yang belum aman tidak ikut dihapus.
- Logout meminta konfirmasi dan menjelaskan bahwa antrean lokal tetap tersimpan; sinkronisasi berlanjut setelah login lagi dengan akun dan outlet asal.
- Build Android lokal: `versionName=0.3.28`, `versionCode=328`; APK debug bukan APK rilis produksi.

## [0.3.27]

### Fixed — Nama pelanggan Open Bill dan laporan sesi lama
- Saat Open Bill dibayar, nama pelanggan terbaru dari keranjang disimpan; menghapus nama pelanggan secara sengaja juga tersimpan, tanpa kembali ke nama lama.
- Riwayat sesi memvalidasi rincian laporan server memakai aturan yang sama dengan pratinjau tutup kasir, menampilkan status pemuatan/kegagalan, dan mengosongkan laporan lama sebelum mengambil sesi lain.
- Build lokal: `versionName=0.3.27`, `versionCode=327`; APK debug belum ditandatangani dengan signer produksi dan belum diuji upgrade tanpa uninstall.

## [0.3.26]

### Fixed — Logo struk outlet sesudah gangguan jaringan
- Kegagalan unduh logo struk saat sinkronisasi tidak lagi menandai URL sebagai sudah berhasil. Percobaan berikutnya dapat memuat ulang logo yang sama tanpa kehilangan salinan tersimpan.
- Kegagalan memilih atau mengunggah QRIS statis kini menampilkan pesan di halaman Setelan tanpa mengganti data QRIS outlet.
- Sinkronisasi dan perubahan QRIS/logo struk kini dikunci ke outlet asal; respons lambat atau perpindahan outlet tidak dapat menimpa QRIS/logo outlet lain.
- Label versi di halaman Setelan mengikuti APK terbaru. Build debug: `versionName=0.3.26`, `versionCode=326`; bukan APK rilis produksi.

## [0.3.25]

### Added — Pembayaran campuran dengan alokasi tender
- Kasir dapat membagi nominal ke tunai, QRIS, transfer, dan EDC; total alokasi harus sama dengan uang diterima. Kembalian hanya dikurangi dari tender tunai.
- Alokasi disimpan dalam transaksi lokal, dikirim ke backend sebagai array, dan ditarik kembali ke SQLite JSON text; transaksi lama tetap memakai kolom nullable tanpa kehilangan data.
- Sesi kasir, struk, laporan PDF, detail transaksi, dan audit Void memakai nominal tender; Void tunai dibatasi bagian tunai bersih setelah kembalian. Transaksi legacy `mixed` tanpa alokasi ditandai tidak diketahui, tidak ditebak.
- Foto bukti mixed dapat terkait ke satu tender non-tunai beserta nominalnya; foto tidak otomatis mengonfirmasi pembayaran dan QRIS statis harus dicek di aplikasi merchant.
- Debug build target: `versionName=0.3.25`, `versionCode=325`; debug signing only, not for production release.

## [0.3.24]

### Fixed — Detail outlet, laporan refund historis, dan hard reset
- Edit outlet di APK menyimpan nama, alamat, dan telepon melalui API Owner-scoped; batas input mengikuti kolom database.
- Struk sesi tidak lagi menyebut “refund belum diverifikasi” seolah refund baru gagal. Laporan sementara menyatakan verifikasi sesi server belum selesai; refund historis hanya dirinci setelah respons server valid.
- Hard reset backend menghapus relasi variasi dan pratinjau impor database untuk ID tenant lama sebelum membuat toko baru.
- Debug build target: `versionName=0.3.24`, `versionCode=324`; debug signing only, not for production release.

## [0.3.23]

### Changed — Keterangan pengembalian transaksi non-tunai
- Void hanya mencatat pembatalan dan audit di aplikasi. Pengembalian QRIS, transfer, atau EDC dilakukan dan direkonsiliasikan lewat penyedia pembayaran asal di luar aplikasi.
- Debug build target: `versionName=0.3.23`, `versionCode=323`; debug signing only, not for production release.

## [0.3.22]

### Changed — Urutan input item manual di POS
- Kasir memasukkan harga satuan terlebih dahulu, lalu keterangan item, sebelum menambahkan item ke keranjang.
- Item manual tetap hanya sementara di keranjang dan tidak dibuat sebagai produk katalog sebelum pembayaran berhasil.
- Membuang item atau membatalkan keranjang sebelum pembayaran tidak membuat produk.
- Debug build target: `versionName=0.3.22`, `versionCode=322`; debug signing only, not for production release.

## [0.3.21]

### Added — POSIR outlet settings and product variations
- Added Owner request/approve/reject flow for cashier Void; cashier can also use Owner password. Void history remains auditable.
- Added dedicated outlet page for outlet creation and edits to name, address, and phone, then explicit outlet selection. Existing name-only clients retain saved contact details.
- QRIS payload and shared receipt settings (including receipt logo) now load and save through outlet-scoped cloud settings; printer pairing and paper width remain device-local.
- Added mobile CRUD for modifier groups/options and product assignments using existing local sync/outbox entities.
- Manual catalog promotion now uses exact names and sale snapshots do not append free-text description to promoted manual product names.
- Debug build target: `versionName=0.3.21`, `versionCode=321`; debug signing only, not for production release.

## [0.3.20]

### Changed — Tata letak export laporan PDF
- Laporan PDF memakai header toko dan periode yang jelas, kartu ringkasan, tabel metode pembayaran, serta rincian per transaksi dalam kolom produk, jumlah, harga, dan subtotal.
- Status transaksi, transaksi offline, pagination, dan nomor halaman tetap terlihat saat laporan panjang.
- Catatan sumber data tetap menjelaskan bahwa ekspor memakai data lokal; server tidak diperiksa ulang, refund perangkat lain mungkin belum termuat, dan pembayaran campuran tidak dialokasikan per tender.
- Build Android lokal: `versionName=0.3.20`, `versionCode=320`; APK debug bukan signer produksi.

## [0.3.19]

### Fixed — Pemilihan toko dan pemulihan data lokal
- Tombol pilih toko menampilkan error untuk sesi, akses toko, route backend, dan koneksi alih-alih gagal tanpa penjelasan.
- Setelah server mengonfirmasi pilihan toko, aplikasi membuka kasir tanpa menunggu sinkronisasi jaringan; sinkronisasi awal berjalan di latar belakang.
- Kegagalan masuk toko tidak menghapus SQLite, antrean transaksi, atau bukti pembayaran.
- Build Android lokal: `versionName=0.3.19`, `versionCode=319`; APK debug bukan signer produksi.

## [0.3.18]

### Added — Pratinjau dan struk tutup sesi kasir
- Sebelum menutup, kasir melihat pemasukan per metode, jumlah pesanan, ringkasan produk/variasi, refund, modal awal, kas manual, kas diharapkan, dan selisih uang aktual.
- Ringkasan mengikuti rentang sesi buka–tutup, bukan batas hari kalender; Open Bill yang belum dibayar tidak dihitung.
- Refund dimuat dari API per sesi. Jika refund belum terverifikasi atau alokasi pembayaran campuran belum tersedia, UI meminta konfirmasi dan menandai laporan sebagai sementara.
- Sesudah penutupan tersimpan, kasir dapat mencetak laporan melalui printer thermal. Kegagalan printer tidak membatalkan penutupan.
- Build Android lokal: `versionName=0.3.18`, `versionCode=318`; APK debug memakai debug signing dan bukan signer produksi.

## [0.3.17]

### Added — Pemulihan toko, variasi, refund, dan PDF
- Pemilik dapat memilih toko setelah login, membuat cabang baru, dan mengimpor data lokal lama dengan backup lokal, pratinjau, persetujuan Owner, ID retry stabil, serta ACK per batch. Manifest lama 8 entitas tetap kompatibel; data variasi memakai 11 entitas.
- Checkout mendukung variasi produk wajib/opsional, harga tambahan per unit, dan snapshot agar struk lama tidak berubah. Transaksi tetap mensyaratkan sesi kasir aktif.
- Refund hanya final saat online, untuk transaksi yang sudah tersinkron dan dikonfirmasi ulang dengan password; UUID idempotensi disimpan untuk retry. Stok tidak dikembalikan otomatis.
- Laporan dapat diekspor ke PDF dengan transaksi, status sync, metode bayar, dan refund server yang telah dikonfirmasi pada perangkat ini. Refund dari perangkat lain belum termuat; pembayaran campuran belum memiliki alokasi nilai per metode.
- Build lokal memakai `versionName=0.3.17`, `versionCode=317`; APK debug bukan signer produksi.

### Added — Variasi produk, refund online, dan laporan
- Checkout mendukung snapshot opsi produk wajib/opsional dan harga variasi; manifest pemulihan 11 entitas dipakai jika perangkat memiliki data variasi, sementara format lama 8 entitas tetap didukung.
- Refund transaksi dilakukan online oleh Owner/Admin, dengan password ulang, UUID idempotensi yang dipertahankan saat retry, dan konfirmasi hanya setelah server menjawab. Refund tidak mengubah transaksi asal atau memulihkan stok otomatis.
- PDF mencantumkan refund yang sudah dikonfirmasi server dan tersimpan pada perangkat saat ini. Refund cloud yang hanya dibuat dari perangkat lain belum dapat ditampilkan karena API belum menyediakan endpoint riwayat refund; metode pembayaran campuran tetap berupa total transaksi, bukan alokasi tender.
- Variasi wajib tetap bergantung pada feature flag backend dan tidak boleh diaktifkan sebelum semua APK klien mendukung pilihan variasi.

## [0.3.16]

### Fixed — Pemulihan login setelah upgrade APK
- Login ke akun/toko asal kini tidak terhalang antrean `pending`/`failed` atau perubahan role Kasir→Owner pada user dan toko yang sama.
- Jika akun/toko tidak cocok atau asal data lokal tidak pasti, APK masuk mode pemulihan terbatas; POS dan sync tetap ditahan tanpa menghapus SQLite, outbox, atau bukti pembayaran.
- Bukti pembayaran lokal ikut melindungi transisi toko sampai upload selesai.
- Build Android lokal dan CI memakai `versionName=0.3.16`, `versionCode=316` agar dapat memperbarui APK rilis 0.3.15.

## [0.3.15]

### Added — Registrasi dan setup toko sebelum memakai POS
- Login email/password atau Google membawa akun Owner baru ke wizard profil, usaha, dan cabang pertama; draft disimpan di backend agar dapat dilanjutkan.
- Akses POS dan sinkronisasi ditahan sampai setup selesai. Data SQLite lokal dipertahankan pada attach Owner pertama.
- Build Android lokal: `versionName=0.3.15`, `versionCode=12`; CI tetap dapat override lewat `appVersionCode` dan `appVersionName`.

## [0.3.14]

### Fixed — Konfigurasi Google Sign-In Android
- Samakan Web Client ID Android dengan backend agar ID token dapat diverifikasi setelah OAuth Android menerima aplikasi.

### Changed — Penomoran versi
- Build Android lokal: `versionName=0.3.14`, `versionCode=11`; CI tetap dapat override lewat `appVersionCode` dan `appVersionName`.

## [0.3.13]

### Fixed — Login cloud tanpa membuang data POS lokal
- Attach cloud pertama oleh Owner mempertahankan database SQLite dan outbox agar produk serta transaksi lokal dapat disinkronkan setelah login.
- Registrasi backend membuat akun, outlet, dan token secara atomik agar kegagalan di tengah proses tidak meninggalkan akun parsial.

### Changed — Penomoran versi
- Build Android lokal: `versionName=0.3.13`, `versionCode=10`; CI tetap dapat override lewat `appVersionCode` dan `appVersionName`.

## [0.3.12]

### Fixed — Item keranjang tidak tampil pada panel pesanan lebar
- Daftarkan `CartLines` secara eksplisit pada `PosPage`; panel kini merender baris produk, jumlah, dan kontrol item, bukan hanya subtotal/total.

### Changed — Penomoran versi
- Build Android lokal: `versionName=0.3.12`, `versionCode=9`; CI tetap dapat override lewat `appVersionCode` dan `appVersionName`.

## [0.3.11]

### Changed — Nama pemilik tidak dicetak pada struk
- Nama pemilik tetap tersedia di profil/dashboard, tetapi dihilangkan dari struk transaksi, cetak ulang, dan pratinjau struk.

### Changed — Penomoran versi
- Build Android lokal: `versionName=0.3.11`, `versionCode=8`; CI tetap dapat override lewat `appVersionCode` dan `appVersionName`.

## [0.3.10]

### Added — Desain kasir responsif, nego item, dan bukti pembayaran
- Tes Node untuk kalkulasi harga nego/diskon, threshold stok offline, lease monotonic tepat 60 menit/rollback/reboot, validasi foto/metode/nominal, ACK gating, dan respons upload 201/200/409.
- Layout layar lebar menampilkan katalog dan panel pesanan berdampingan; ponsel mempertahankan katalog dan keranjang adaptif.
- Editor item mendukung jumlah, diskon manual, harga nego untuk total baris, dan deskripsi. Harga nego disimpan sebagai diskon item agar `price_snapshot × qty - discount = line_total` tetap cocok dengan kontrak sync.
- Bukti foto QRIS/transfer/EDC disimpan di antrean SQLite privat dalam transaksi bersama sale/cashflow, lalu diunggah multipart hanya setelah baris sale dan cashflow bersih/ACK. Kegagalan dan 409 mempertahankan foto/idempotency key. Share sheet hanya dibuka setelah tindakan eksplisit.
- Checkout Cloud memerlukan sesi Cloud untuk operasi online, pull online sukses sebelum jual online, blok stok tracked <=2 saat offline, dan batas lease 60 menit berbasis elapsedRealtime + Android boot count; antrean sync tetap dapat diproses.

### Changed — Penomoran versi
- Build Android lokal: `versionName=0.3.10`, `versionCode=7`; versi web dan label Setelan ikut diperbarui. CI tetap dapat override lewat `appVersionCode` dan `appVersionName`.

## [0.3.9]

### Added
- Editor baris keranjang: jumlah, diskon manual, total nego, dan deskripsi; simpan harga asli dan diskon item pada snapshot penjualan.

### Changed
- Build Android lokal: `versionName=0.3.9`, `versionCode=6`; label Setelan dan versi web diperbarui. CI tetap bisa override versi.

## [0.3.8]

### Fixed — Angka struk thermal
- Normalisasi spasi non-breaking dari format rupiah menjadi spasi ASCII agar printer ESC/POS tidak menampilkan karakter tak didukung; pertahankan nominal utuh saat label terlalu panjang.
- Kirim data Bluetooth dalam potongan terbatas dengan jeda singkat agar raster logo dan teks tidak membanjiri buffer printer; perbaiki transfer USB parsial dan hentikan transfer nol byte.

### Changed — Penomoran versi
- Build Android lokal: `versionName=0.3.8`, `versionCode=5`; versi web dan label Setelan ikut diperbarui. CI tetap dapat override lewat `appVersionCode` dan `appVersionName`.

## [0.3.7]

### Added — Opsi tampilkan judul POSIR pada struk
- Tambahkan checkbox untuk menampilkan atau menyembunyikan judul struk bawaan
  `POSIR - POS Kasir Pintar`; berlaku di preview, cetak uji, checkout, dan cetak ulang.
- Pengaturan tersimpan lokal; default aktif agar struk lama tetap konsisten.

### Changed — Penomoran versi
- Build Android lokal: `versionName=0.3.7`, `versionCode=4`; versi web dan
  label Setelan ikut diperbarui. CI tetap dapat override lewat
  `appVersionCode` dan `appVersionName`.

## [0.3.6]

### Added — Konfigurasi struk device-local
- Pengaturan logo PNG/JPG, header/footer, mode ringkas, dan nama produk satu baris pada halaman Printer; pratinjau langsung dan penyimpanan lokal.
- Logo ikut dicetak sebagai raster ESC/POS pada printer thermal, serta tampil pada dialog cetak web. Logo input dibatasi 1 MB dan dikonversi ke PNG sebelum disimpan.
- Cetak transaksi checkout dan cetak ulang memakai semua opsi tersimpan.

### Changed — Penomoran versi
- Build Android lokal: `versionName=0.3.6`, `versionCode=3`; versi web dan label versi di halaman Setelan selaras. CI tetap dapat menentukan versi melalui `appVersionCode` dan `appVersionName`.

- Fork basis POS open-source: rebrand UI Android menjadi POSIR, ganti package menjadi `com.carubra.pos`,
  dan arahkan default API ke `https://app.carubra.com/api/v1`. Package baru
  tidak memigrasikan data lokal upstream; OAuth Android perlu registrasi ulang.

## [0.3.5]

### Fixed — Tombol tambah adaptif pada layar mobile
- FAB Cashflow dan Produk kini berada di atas navigasi bawah dan footer sesuai
  tinggi aktual yang diukur dengan `ResizeObserver`, tanpa jarak vertikal tetap.
  Posisi ikut berubah ketika ukuran layar, orientasi, atau inset perangkat berubah.
- Kedua tombol tambah memperoleh label aksesibilitas yang jelas.

### Changed — Penomoran versi
- Build Android lokal: `versionName=0.3.5`, `versionCode=2`; versi web dan
  label versi di halaman Setelan selaras. CI tetap dapat menentukan versi
  melalui `appVersionCode` dan `appVersionName`.

## [0.3.4] — 2026-09-05

### Fixed — Recovery sync, retry manual, cashflow lokal, dan keamanan outlet
- Seed sembilan kategori cashflow bawaan kini dibuat device-local dalam keadaan
  bersih (`dirty=0`, tanpa outbox), sehingga recovery sebelum push tidak membuat
  envelope upload untuk baseline perangkat. Migrasi client v6 membersihkan hanya
  cohort lengkap sembilan default legacy pada timestamp yang sama; satu row ekstra,
  diubah, remote, terhapus, versioned, atau outboxed mempertahankan seluruh cohort
  untuk sync.
- Panel Store/Koneksi kini diperbarui setelah siklus startup dan periodik engine:
  penolakan push tetap `failed`, mengalahkan label sukses, dan hanya tombol
  **Coba lagi** yang mengantrekannya kembali (tanpa retry otomatis).
- Pindah atau menambah outlet kini diblokir selama masih ada perubahan `pending`
  atau `failed`; data lokal baru di-reset setelah antrean aman disinkronkan.
- Respons push kini divalidasi sebelum finalisasi: setiap ID `acked` atau
  `rejected` harus berasal dari batch outbox yang baru dikirim dan tidak boleh
  muncul lebih dari sekali. Respons tidak valid menjadi galat tanpa
  memfinalisasi outbox di luar batch tersebut.

### Security — impor spreadsheet dan kredensial Android
- Parser impor CSV/XLSX diganti dengan pra-pemeriksaan sebelum pratinjau atau
  penulisan data. Berkas rusak, macro, external link, package tersemat, formula
  spreadsheet, relasi/XML tidak aman, dan formula CSV ditolak. Ekspor CSV juga
  menambahkan apostrof pada nilai yang dimulai dengan `=`, `+`, `-`, atau `@`
  agar spreadsheet tidak menjalankannya sebagai formula.
- Kredensial akun Android kini disimpan dengan enkripsi Android Keystore.
  Migrasi menulis penyimpanan aman sebelum menghapus token SQLite lama; kegagalan
  secure-store atau pembersihan migrasi gagal tertutup agar token plaintext tidak
  dipakai dan data yang diperlukan untuk pemulihan tidak hilang. Backup Android
  dinonaktifkan, dengan aturan backup/data transfer yang mengecualikan database
  dan shared preferences.

## [0.3.3] — 2026-09-04

### Added — Open Bill: tahan transaksi tanpa efek finansial
- Lifecycle Open Bill terdokumentasi: **open → completed**, **open → tombstoned**
  untuk discard, dan **completed → void**. Hold sudah memiliki nomor sale dan
  snapshot item immutable, tetapi **sold_at** masih **null** dan belum mengubah
  stok, sesi kasir, akuntansi, laporan, atau cashflow.
- Kontrak sync API v1 diperluas secara additive untuk **sales.open_bill_label**,
  **opened_at**, **origin_device_id**, dan **sold_at** nullable. Open Bill tetap
  memakai push/pull entity biasa, source device menjadi satu-satunya perangkat
  yang dapat melanjutkan/re-hold/discard/bayar, dan tampilan dashboard POSIR bersifat
  read-only. Lihat **docs/features/open-bill.md**.

## [0.3.2] — 2026-08-14

### Changed — Identitas visual: ikon peluncur & splash sendiri
- **Ikon bawaan Capacitor diganti lambang POSIR**: struk dengan sobekan
  bawah di atas kotak hitam-arang `#222933`. Satu sumber SVG menurunkan semua
  ukuran, jadi tidak ada varian yang ketinggalan waktu warnanya berubah.
- Lengkap untuk semua density: legacy 48–192, round, dan **foreground adaptif**
  108–432 dengan lambang di 44% kanvas supaya tetap utuh dipotong mask bulat
  maupun squircle. Splash mengikuti warna surface aplikasi.
- Latar ikon adaptif pindah dari `#FFFFFF` ke warna merek, dan
  `drawable/ic_launcher_background.xml` yang tidak dirujuk siapa pun dihapus —
  dua sumber warna latar cuma menunggu untuk beda diam-diam.
- `theme-color` di `index.html` ikut disamakan, dan lambang yang sama dipakai
  favicon serta panel web POSIR: satu produk kelihatan satu di HP maupun
  browser.

## [0.3.1] — 2026-08-13

### Fixed — Gambar barcode tak ikut berubah setelah barcode produk diupdate
- **`renderBarcodeSvg()` sekarang selalu mengosongkan `<svg>`-nya sendiri.** Untuk
  input tak sah, `ErrorHandler.handleCatch()` JsBarcode mengganti `api.render`
  jadi **no-op**, sedangkan satu-satunya yang menghapus anak `<svg>` ada *di
  dalam* `render()` — jadi gambar lama nyangkut alih-alih hilang.
- **Selisih check digit otomatis kini ditampilkan.** EAN-13/EAN-8/UPC/ITF-14
  melengkapi digit terakhirnya sendiri, jadi angka di gambar bisa beda dari yang
  tersimpan. `effectiveBarcodeValue()` baru; form produk & sheet barcode
  menampilkan "Tergambar sebagai …". Ini penyebab utama laporan "gambar tidak
  ter-update" padahal caption-nya berubah.
- **`BarcodeSheet`**: status render eksplisit (`idle`/`rendering`/`ok`/`invalid`/
  `empty`) menggantikan `valid` yang tak pernah di-reset, token urutan untuk
  membuang hasil render usang, dan `:key` pada `<svg>` (nilai + tipe).
- **Form produk**: pesan barcode tak sah dipertegas (gak bisa digambar sama
  sekali), plus **tombol saran tipe** — disarankan, tak pernah diganti otomatis,
  supaya typo tak tertutupi simbologi yang lebih permisif.
- Smoke test: edit barcode → gambar ikut berubah; barcode tak sah → tak ada sisa
  `<rect>` & tombol bagikan mati; check digit otomatis diberitahukan.

## [0.3.0] — 2026-08-13

### Added — Barcode: tipe, render, scan kasir, impor/ekspor produk
- **Kolom `products.barcode_type`** (migrasi client **v4**, default **`EAN13`**) +
  index `idx_products_barcode`. Ikut sync **tanpa perubahan kode sync** — outbox
  mengirim row penuh, server memfilter kolom lewat `Schema::getColumnListing()`.
- **`src/lib/barcode.ts`** — satu-satunya modul yang tahu JsBarcode (lazy import):
  daftar simbologi ritel (EAN13/CODE128/EAN8/UPC/CODE39/ITF14), validasi lewat
  callback `valid` bawaan JsBarcode (termasuk check digit), tebak tipe dari nilai,
  render ke SVG/PNG.
- **Form produk**: pilihan tipe barcode, validasi live (peringatan, **tidak**
  memblokir simpan), tombol **scan** untuk mengisi field dari kamera, dan prefill
  dari `?barcode=…`.
- **Sheet "lihat barcode"** di daftar produk — barcode dirender di kartu putih
  (kontras, bukan warna tema) + **Bagikan / Simpan Gambar** (PNG).
- **Mode scan kasir `/pos/scan`** — kamera **45dvh di atas (bukan fullscreen)**,
  keranjang di bawah, total + Bayar di footer. Barcode dikenal → langsung masuk
  keranjang (getar + beep + toast); produk nonaktif/habis → toast merah; barcode
  asing → tawaran **Buat Produk Baru**. Anti-dobel 1500 ms/kode.
  Bayar → `/pos?pay=1` supaya **checkout tetap satu jalur** di `PosPage`.
- **`ScannerCapability`** di capability registry (pola sama dengan printer).
  `WebScanner` (`getUserMedia` + `<video>` inline) dipakai di web **dan** Android;
  decode `BarcodeDetector` bawaan platform → fallback `@zxing/browser`, ROI pita
  tengah, ~10 fps. Manifest Android menambah izin `CAMERA` (+ fitur kamera/autofocus
  `required=false`).
- **Impor/ekspor produk CSV & XLSX** — header Bahasa Indonesia (+ alias EN),
  kategori sebagai nama (dibuat otomatis saat impor), tombol unduh template.
  **Baris yang barcode-nya sudah ada dilewati** (termasuk duplikat di dalam file);
  baris tanpa barcode tetap diimpor. Penulisan per chunk 300 baris di atas handle
  `tx`, `load()` sekali di akhir.
- Baris keranjang di-extract jadi `components/pos/CartLines.vue` (dipakai
  `CartSheet` + `ScanPage`), helper simpan/bagikan file jadi `src/lib/download.ts`
  (dipakai xlsx, csv, dan PNG barcode).
- Docs: **`docs/features/barcode-scan.md`** (baru) + pembaruan
  `product-management.md`, `point-of-sale.md`, `architecture.md`,
  `api/carubra-pos-api-v1.md`.

### Fixed
- **Overlay "Transaksi Berhasil" & splash screen kepotong kiri-kanan di layar lebar.**
  Dua-duanya masih membawa `mx-auto max-w-md` **di elemen `fixed inset-0` yang
  sekaligus jadi latar** — sisa era frame app di-cap `max-w-md` global (dihapus di
  0.2.0). Akibatnya latarnya cuma 448px di tengah dan halaman di belakangnya nongol
  di sisi kiri-kanan. Sekarang ikut pola `BottomSheet`: latar full-bleed, isinya yang
  dibatasi `max-w-md`. Smoke test menjaga lebar overlay sukses = lebar viewport.
- `scripts/smoke.mjs`: `getByRole('link', { name: 'Kasir' })` ambigu sejak sidebar
  tablet menambah "Sesi Kasir" → dikunci dengan `exact: true`.

## [0.2.0] — 2026-08-06

### Changed — Redesign UI + dukungan tablet/iPad
- **Tema warna baru — monokrom** (`src/assets/index.css`): latar **abu-abu netral
  sejuk** + kartu putih + **aksen hitam/charcoal** (`--primary`) untuk tombol, chip
  terpilih & nav aktif. **Biru (`--info`) khusus harga/uang**, dan **`--hero`**
  (charcoal, konsisten light & dark) untuk header gelap. Dark mode = charcoal dengan
  aksen terang. Terang jadi default, dark tetap didukung. `--radius` 0.75rem →
  **1rem**. Semua chrome ikut otomatis karena berbasis token. Referensi: Kopag
  Mobile POS. Spec lengkap di **`docs/DESIGN.md`** (baru).
- **Layout responsif** — di **≥md (tablet/iPad)** muncul **sidebar kiri**
  (`src/components/layout/SideNav.vue`, menu lengkap) & bottom-nav disembunyikan;
  di HP tetap `BottomNav`. Sumber item nav disatukan di
  **`src/components/layout/navItems.ts`** (dipakai BottomNav + SideNav). Frame app
  tak lagi di-cap `max-w-md` global (`src/App.vue`).
- **Home** (`src/pages/HomePage.vue`): tetap desain awal — **header hero gelap**
  (gradient charcoal) berisi profil toko + banner koneksi cloud, lalu panel menu
  membulat (`-mt-6 rounded-t-3xl`) yang menimpa hero; grid menu responsif `2→3→4`.
- **Warna semantik konsisten** — `emerald/rose/amber` yang di-hardcode di
  Cashflow/POS/Kasir/Transaksi/Reports dirutekan ke token **`success`/`destructive`/
  `warning`**; header summary pakai **`hero`**; harga produk pakai **`text-info`**
  (biru). Grid produk & POS melebar di tablet; FAB & save-bar diposisikan ulang
  agar benar di layout lebar. Grafik Reports: penjualan charcoal, kas hijau/merah.
- **Tombol "Masuk dengan Google"** (`src/pages/settings/ConnectPage.vue`) dibuat
  sesuai brand guideline Google: tombol putih ber-border, **logo G 4 warna**, +
  spinner saat loading.

### Fixed — Kategori cashflow default dijamin selalu ada
- Sebelumnya default cuma di-seed **sekali** di migration v2 → setelah **pindah
  outlet** (`resetLocalBusinessData` menghapus `cashflow_categories`, termasuk
  sistem **'Penjualan'**) kategori hilang & tak terisi ulang; checkout lalu
  mencatat pemasukan `category_id = null` ("Tanpa kategori").
- **`src/db/seedCashflow.ts`** baru: `seedDefaultCashflowCategories(db)` —
  **idempotent by name** (skip yang sudah ada), device-local (`dirty=1`, tanpa
  outbox → tak di-push). Dipanggil **tiap boot** (`initDb` setelah migrasi) &
  **setelah reset** (`resetLocalBusinessData`), jadi 'Penjualan' & kawan-kawan
  selalu balik. Migration v2 kini memanggil fungsi yang sama (sumber tunggal).
- **Logout tidak menghapus data lokal** (perilaku tetap) — cukup dijamin ada.
- Set default diperluas jadi 9: income **Penjualan** (sistem), **Modal / Setoran**,
  **Pendapatan Lain**; expense **Belanja Stok**, **Gaji Karyawan**, **Sewa Tempat**,
  **Listrik & Air**, **Operasional**, **Lain-lain**. Install lama otomatis dapat
  kategori baru saat boot (idempotent, tanpa migration tambahan).

### Added — Laporan/analitik (grafik ApexCharts)
- **Menu "Laporan" baru** di Home → `/reports` (`src/pages/reports/ReportsPage.vue`
  + store read-only `src/stores/reports.ts`, terpisah agar tak mengganggu `range`
  store sales/cashflow). Melengkapi item PRD "Laporan/analitik lanjutan — menyusul".
- **KPI "Hari ini"** (selalu hari ini, independen filter): penjualan hari ini
  (total + jumlah transaksi) dan pemasukan vs pengeluaran hari ini.
- **Grafik tren ApexCharts** (`apexcharts` + `vue3-apexcharts`, di-import lokal di
  page → masuk chunk lazy `/reports`, bundle utama tetap ramping): **toggle sumber
  Transaksi/Cashflow** — sales = 1 seri bar total/hari, cashflow = 2 seri
  (pemasukan debit vs pengeluaran credit)/hari. Sumbu-x dari daftar hari rentang
  (termasuk hari kosong), ikut `DateRangeFilter` (default Minggu ini), tooltip &
  label sumbu-Y pakai `formatRupiah`, tema grafik ikut dark/light.
- **Export Excel** reuse `sales.buildExport`/`cashflow.buildExport` via
  `ExportDialog` (prop `buildSheets` di-switch sesuai sumber aktif).

### Changed — DateRangeFilter dirapikan (anti-overflow)
- Preset **"Kemarin" dihapus** (`today/week/month` + Kustom) agar barisan pill tak
  overflow/terpotong di layar sempit. Berdampak ke Transaksi, Cashflow, Laporan,
  dan semua dialog Export yang berbagi komponen ini.
- Mode **Kustom**: input **Dari/Sampai** jadi 2 kolom grid + tombol **Terapkan**
  full-width di bawah — sebelumnya tombol overflow saat sempit.

### Changed — Banner koneksi cloud di Home
- Badge **"Segera"** dihapus dari banner — fitur login online/sync sudah nyata di
  halaman **Setelan** (kartu koneksi cloud), jadi label "Segera" tak lagi relevan.
  Banner tetap ada & tetap mengarah ke `/settings`.

### Added — CI: build APK otomatis saat Release + versioning dari tag
- **Workflow `.github/workflows/release-apk.yml`** (trigger `release: published`):
  tiap bikin **Release** di GitHub → APK ke-build & **otomatis ditempel** ke Release
  itu (`softprops/action-gh-release`). Runner: Node 22, JDK 21 (temurin), Android SDK
  36 (`platforms;android-36` + `build-tools;36.0.0`) → `npm ci` → `npm run build` →
  `npx cap sync android` → `./gradlew assembleDebug`.
- **Versioning otomatis dari tag** `vX.Y.Z`: `versionName = X.Y.Z`,
  `versionCode = X*10000 + Y*100 + Z` (mis. `v1.3.0` → `10300`, selalu naik). Tag
  non-semver → build gagal dengan pesan jelas. `android/app/build.gradle` kini baca
  `-PappVersionCode/-PappVersionName` (fallback `1`/`"1.0"` untuk build lokal).
- **Debug-signed** (pakai `android/debug.keystore` yang di-commit) → **nol secret**,
  APK langsung bisa side-load & Google Sign-In tetap jalan (SHA-1 sudah terdaftar).
  Env web opsional dari **repo Variables** `VITE_API_BASE_URL` & `VITE_GOOGLE_CLIENT_ID`
  (kalau kosong, APK tetap ke-build; login/sync aktif setelah Variables diisi).

### Fixed — Tombol back hardware Android
- Sebelumnya back hardware **menutup app** dari halaman mana pun (tak ada listener
  `backButton`). Kini `@capacitor/app` dipasang + handler di `useHardwareBack()`
  (`src/composables/`, dipakai di `App.vue`):
  - **Home** → tekan back **2×** untuk keluar (hint "Tekan sekali lagi untuk keluar"
    ~2 detik; back kedua <2s → `App.exitApp()`).
  - **Halaman lain** → mundur sesuai riwayat (`router.back()`), fallback ke Home
    bila riwayat kosong (`goBackOrHome`).
  - **`/lock`** → back di-swallow (tetap terkunci).
- Tombol back di `AppHeader` ikut pakai `goBackOrHome()` → aman saat riwayat kosong.
- Listener hanya aktif di native (`Capacitor.isNativePlatform()`); web tak berubah.

### Added — Printer thermal: transport native Bluetooth & USB
- **Plugin native `ThermalPrinter`** (`android/app/src/main/java/.../
  ThermalPrinterPlugin.java`, didaftarkan di `MainActivity.java`): `listBluetooth`,
  `listUsb`, `print({connection,id,data(base64)})`.
- **Bluetooth Classic (SPP):** `BluetoothSocket` UUID `0x1101`, IO di background
  thread, izin **BLUETOOTH_CONNECT** (API 31+) via sistem izin Capacitor; hanya
  device paired (tanpa SCAN/lokasi).
- **USB:** cari interface printer (kelas 7) → bulk-OUT endpoint → izin per-device
  (`UsbManager.requestPermission` + `BroadcastReceiver`) → `bulkTransfer` per 16KB.
- **Tanpa dependency eksternal (bukan DantSu):** byte ESC/POS sudah dibentuk di JS,
  jadi lapisan native cuma "kabel" — pakai API Android bawaan, nol dep Gradle.
- **JS:** `printers/nativePlugin.ts` (`registerPlugin('ThermalPrinter')`) +
  `printers/capacitorThermalTransport.ts`; dipasang di `bootstrap.ts` lewat
  `setPrinterTransport(...)` (native saja) — **tanpa ubah encoder/capability/UI/
  checkout**. Manifest: BLUETOOTH(+ADMIN) `maxSdkVersion=30`, BLUETOOTH_CONNECT,
  `uses-feature usb.host`.

### Added — Printer thermal (layer software ESC/POS)
- **Encoder ESC/POS** (`src/lib/escpos.ts`): `encodeReceipt(job) → Uint8Array`
  (init, align, bold, ukuran, potong). Murni & bebas hardware.
- **Seam transport** (`printers/transport.ts`): interface `PrinterTransport`
  (available/connections/list/print) + `nullTransport` default; plugin native
  BT/USB dipasang belakangan via `setPrinterTransport()` — **tanpa ubah core**.
- **`ThermalPrinter`** capability (`printers/thermalPrinter.ts`) menggantikan
  WebPreviewPrinter di build native; `isAvailable()` = transport ada + printer
  terpilih. Web tetap pakai WebPreviewPrinter (dialog browser).
- **Halaman Printer** dirombak: pilih koneksi (Bluetooth/USB) → pindai → pilih
  device (tersimpan device-local di `settings`), pilih lebar kertas 58mm/80mm,
  Test Print + Hapus, dan status "transport belum terpasang" yang informatif.
  `src/stores/printer.ts` dimuat saat boot → cetak ulang pakai lebar kertas benar.
- Catatan: **belum ada plugin Capacitor 8 tunggal untuk BT Classic + USB** →
  transport native (rencana: bungkus DantSu ESCPOS-ThermalPrinter-Android)
  menyusul; layer software di atas sudah final. Lihat
  `docs/features/printer-plugin.md`.

### Added — Export Excel (Transaksi & Cashflow)
- **Export ke Excel `.xlsx`** dari halaman Transaksi & Cashflow (ikon unduh di
  header → **modal** dengan **filter tanggal** yang sama seperti di halaman:
  preset Hari ini/Kemarin/Minggu ini/Bulan ini + kustom) + **loading state**
  ("Menyiapkan…") saat file dibangun.
- **Native (Android):** file ditulis ke cache lalu dibuka via **share sheet**
  (WA/Drive/email). **Web:** unduh langsung. (`src/lib/xlsx.ts`,
  `@capacitor/filesystem` + `@capacitor/share`.)
- **Transaksi** → 2 sheet: `Transaksi` (per struk: metode, status, subtotal,
  diskon, pajak, total, bayar, kembali) + `Item` (rincian item per struk).
  **Cashflow** → 2 sheet: `Cashflow` (per entri) + `Ringkasan` (total per kategori
  + pemasukan/pengeluaran/saldo). Uang diekspor sebagai angka mentah agar bisa
  dijumlah di Excel.
- Query per rentang independen dari filter halaman (`SaleItemRepository.listBetween`
  join `sales`); SheetJS di-*lazy-load* (chunk terpisah, hanya saat export).
- Komponen `src/components/common/ExportDialog.vue` (reusable: date filter +
  loading + error state).

### Added — Phase 7: Build Android
- **Platform Android (Capacitor) ditambahkan & terverifikasi jalan** di device via
  Android Studio. Workflow: `npm run build && npx cap sync android`, atau
  `npm run android:open` (WSL → Android Studio Windows, `scripts/open-android.sh`).
- `org.gradle.vfs.watch=false` (`android/gradle.properties`) — atasi error
  "Incorrect function" saat Gradle build file di filesystem WSL 9p lewat Windows.
- README diperbarui (status Phase 0–7, cara build Android, konfigurasi `.env`).

### Fixed
- **Frame app full-width di HP** (`App.vue`): `max-w-md` sebelumnya di-cap untuk
  semua ukuran → gutter kiri-kanan di HP >448px CSS-px. Kini full-width default;
  center + cap + shadow hanya di layar `≥sm` (tablet/desktop).

### Added — Google Sign-In native (Android)
- **Login Google di-handle native** di Android (`@capgo/capacitor-social-login`):
  `webClientId` = Web OAuth Client ID dipakai sebagai `server_client_id`, plugin
  balikin **ID token** yang diverifikasi server (`POST /auth/google`). Web tetap
  email/password.
- **Debug keystore bersama di-commit** (`android/debug.keystore`, kredensial
  standar `android`) + `signingConfigs.debug` di `android/app/build.gradle` →
  **SHA-1 konsisten di semua mesin** (WSL/Windows/CI), cukup daftar SHA-1 sekali.
  Keystore debug bukan rahasia.
- `mapGoogleError()` (`src/services/auth/google.ts`): error native → pesan
  actionable (DEVELOPER_ERROR/SHA-1, code 10, cancel, network).
- Docs baru `docs/features/google-signin-android.md`: langkah registrasi OAuth di
  Google Cloud Console (package `com.carubra.pos` + SHA-1
  `55:E5:…:7E:9C`), pakai **Web** Client ID di `VITE_GOOGLE_CLIENT_ID`.

### Added — Phase 6C: Integrasi FE ↔ backend POSIR (sync aktif)
- **HTTP client** (`src/services/api/`): `ApiClient` (auth/sync/stores/health) +
  `config.ts` baca `VITE_API_BASE_URL` & `VITE_GOOGLE_CLIENT_ID` dari `.env`.
- **Store akun** (`stores/account.ts`): token Sanctum + toko aktif (device-local
  di tabel `settings`), login **email/password**, **register**, Google native, dan
  ganti toko. **Store sync** (`stores/sync.ts`) + `SyncEngine`: push outbox → pull
  per-entity (LWW/tombstone, cursor), auto-sync saat online (`@capacitor/network`).
- **Halaman Sambungkan** (`/connect`, `ConnectPage.vue`): tab **Masuk / Daftar**
  (register isi nama + konfirmasi sandi), pilih toko, status sync + "Sync sekarang".
  Base URL diambil dari `.env` (tak ditampilkan). Google Sign-In dibatasi
  **Android-only** (di web pakai email/password).
- **Manajemen outlet in-app**: dari halaman Sambungkan bisa **tambah outlet baru**
  & **ganti nama outlet** (khusus owner) + pilih outlet aktif —
  `account.createStore/renameStore` → `POST/PATCH /stores`.
- **Kartu koneksi cloud** dipindah ke paling atas halaman Setelan.

### Added
- **Filter tanggal di Transaksi & Cashflow**: komponen `DateRangeFilter` dengan
  preset **Hari ini / Kemarin / Minggu ini / Bulan ini** + rentang **kustom
  (dari–sampai)**. Query per rentang lewat `SaleRepository.listBetween` &
  `CashflowEntryRepository.listBetween`; ringkasan atas (total penjualan / saldo,
  pemasukan, pengeluaran, per-kategori) ikut mengikuti rentang yang dipilih.
  Default = bulan berjalan. Helper `src/lib/dateRange.ts` + `startOfDay/endOfDay`.

### Fixed
- **Isolasi data antar-outlet**: SQLite lokal single-tenant, jadi saat **pindah
  outlet** data outlet lama tidak lagi ikut tampil. `resetLocalBusinessData()`
  (`src/db/reset.ts`) membuang 8 tabel bisnis + outbox + `sync_state`, cache media
  in-memory dikosongkan (`media.clear()`), lalu sync menarik ulang data outlet
  baru dari nol. `settings` (device-local) dipertahankan. `ConnectPage` push
  antrean outlet lama dulu sebelum reset supaya perubahan tak hilang. Scoping
  `store_id` di server tetap lewat header `X-Store-Id` tiap push/pull.
- **`device_id` = UUID v7** (timestamp-ordered, unik) via `deviceUuid()`; prefix
  struk pendek diturunkan dari ekor acak (`devicePrefixOf`). Id lama <36 char
  di-upgrade otomatis.
- `.env` / `.env.example`: default `VITE_API_BASE_URL` kini `https://app.carubra.com/api/v1`.

### Added — Phase 6: Kontrak API v1 & backend POSIR
- **Kontrak API v1 difinalisasi** (`docs/api/carubra-pos-api-v1.md`) — sumber kebenaran
  FE↔BE: endpoint auth/sync/stores, payload per entity, LWW/tombstone, RBAC, media.
- **Backend POSIR** tersedia di clone lokal `pos-web`
  (asal: `karuhun-developer/pos-web`): Laravel + Sanctum, sync
  push/pull, multi-toko, RBAC spatie, media storage, OpenAPI Scramble.
- `docs/features/sync-carubra-pos.md` diperbarui menunjuk kontrak; adapter FE
  (`HttpSyncAdapter`/`GoogleAuthProvider` + UI Sync) ditandai **Phase 6C**.

### Added — Phase 5: Login lokal & Kunci PIN
- **Kunci PIN app** (default OFF): toggle "Aktifkan Login" di Setelan membuka
  sheet buat PIN 6 digit (enter → konfirmasi); login aktif setelah PIN tersimpan.
- **PIN bergaram** (`src/lib/crypto.ts`): `makePinHash`/`verifyPin` — SHA-256 via
  Web Crypto, salt 16 byte acak, disimpan `"<saltHex>:<hashHex>"` di
  `settings.pin_hash` (tak pernah plaintext).
- **`stores/auth.ts`**: `isLocked` (login on + PIN ada + belum unlock), `verify`,
  `setPin`, `enableLogin`, `disableLogin` (bersihkan PIN), `lock`.
- **LockPage** (`/lock`) + **router guard** `beforeEach`: app terkunci → semua
  rute dialihkan ke `/lock` (simpan tujuan di `?redirect=`), PIN benar kembali ke
  tujuan; reload = terkunci lagi (status unlock hidup di memori).
- **PinPad** (`components/common/PinPad.vue`): titik PIN + keypad numerik, animasi
  shake saat salah; dipakai LockPage & sheet PIN.
- Setelan Keamanan: **Ubah PIN** & **Kunci Sekarang** saat login aktif.
- Smoke test diperluas: aktifkan login → set PIN → reload terkunci → PIN salah
  ditolak → PIN benar buka + balik ke tujuan → matikan login (bersih).

### Added — Phase 4: Cashflow Ledger
- **CashflowPage**: ringkasan saldo bulan berjalan (pemasukan/pengeluaran/net),
  breakdown per kategori, ledger dikelompokkan per hari dengan net harian.
- **Entri manual** (`CashflowEntryFormPage`): toggle Pemasukan/Pengeluaran,
  pilih kategori, nominal, catatan — mis. gaji karyawan atau belanja stok.
  `direction` diturunkan dari `type` kategori (income→debit, expense→credit),
  `source='manual'`, dan ter-link `session_id` ke sesi kasir aktif saat dibuat.
- Entri dari checkout (`source='sale'`) tampil terkunci (read-only) di ledger.
- **Kelola kategori** (`CashflowCategoriesPage`): tambah/rename/hapus kategori
  income/expense; kategori sistem (Penjualan) terkunci.
- `src/lib/datetime.ts`: `monthKey`/`formatMonth` untuk agregasi bulanan.
- Smoke test diperluas: entri manual pengeluaran → assert `direction='credit'` +
  `source='manual'` + ke-link sesi + memengaruhi `expected_cash` saat tutup kasir.
- Perbaikan smoke test: langkah soft-delete kini buka halaman edit langsung &
  menunggu navigasi balik (hilangkan balapan render yang bikin flaky).

### Added — Phase 3: Buka/Tutup Kasir
- **Sesi kasir** (`cashier_sessions`): buka dengan modal awal, tutup dengan
  menghitung uang fisik vs perkiraan laci.
- `CashierService.open` (tolak bila masih ada sesi terbuka) / `close` (kunci
  `expected_cash`, simpan `counted_cash` + `difference`).
- **Expected cash** = modal awal + penjualan tunai (dari `sales`, bukan cashflow,
  agar QRIS/transfer tak ikut) + kas masuk manual − kas keluar manual; cashflow
  otomatis `source='sale'` di-skip agar tidak dobel-hitung.
- **CashierPage**: kartu sesi aktif dengan ringkasan live (transaksi, tunai,
  perkiraan laci), sheet tutup dengan rincian + selisih live, riwayat sesi.
- POS **link `session_id`** ke sesi aktif tiap checkout + banner status kasir
  (buka/tutup + perkiraan laci); penjualan tetap jalan tanpa sesi (opsional).
- Smoke test diperluas: buka kasir → sale ter-link sesi → tutup dgn selisih.

### Added — Phase 2: Point of Sale + Checkout
- **PosPage**: grid produk + pencarian, tambah ke keranjang, sheet keranjang
  (stepper qty, hormati stok bila `track_stock`), bar keranjang ter-pin di bawah.
- **PaymentDialog**: metode Tunai/QRIS/Transfer, saran nominal uang pas +
  pembulatan, hitung kembalian.
- **CheckoutService** — satu transaksi atomic menulis `sales` + `sale_items`
  (dengan `name_snapshot`/`price_snapshot`) + kurangi stok + `cashflow_entries`
  income kategori sistem *Penjualan*; tiap tulisan punya baris `outbox` sendiri.
- Nomor struk device-prefixed `<PREFIX>-<YYYYMMDD>-<seq>` (prefix dari `device_id`).
- Riwayat transaksi (`TransactionsPage`, dikelompokkan per hari + ringkasan hari ini)
  & detail transaksi (`TransactionDetailPage`) dengan cetak ulang struk.
- Struk lewat `WebPreviewPrinter` (`src/lib/receipt.ts`, dua kolom monospace).
- Perbaikan korektness: `Db.inTransaction` + guard `persist()` di `BaseRepository`
  agar `saveToStore` tidak menutup transaksi checkout di tengah jalan (repo
  dibangun di atas handle `tx` karena `SqliteDb.transaction` reentran).

### Added — QRIS Dinamis
- Setelan **Pembayaran QRIS**: upload gambar QRIS statis toko sekali (decode via
  `jsqr`), disimpan sebagai payload EMV di `settings.qris_payload`.
- Saat pembayaran metode QRIS, PaymentDialog merender QR untuk di-scan pembeli
  dengan tombol **Sudah Bayar** / **Batal**:
  - **QRIS statis** (dinamis mati) → QR toko apa adanya, pembeli ketik nominal manual.
  - **QRIS Dinamis** (`settings.qris_dynamic`, default OFF, aktif bila QRIS statis
    di-upload) → nominal tagihan disuntik ke payload lalu QR baru dirender
    (`qrcode`) — pembeli scan langsung dengan jumlah pas, tanpa ketik manual.
- Algoritma `src/lib/qris.ts` (adaptasi verssache/qris-dinamis): buang CRC lama →
  `010211`→`010212` → sisipkan tag `54<len><nominal>` sebelum `5802ID` → hitung
  ulang CRC16-CCITT (0xFFFF, poly 0x1021). CRC diverifikasi dgn check-vector
  standar (`crc16("123456789") === 29B1`) dan round-trip self-CRC payload dinamis.

### Added — Foto produk (sync-ready)
- Upload foto produk lintas-platform: `@capacitor/camera` (native) / file picker (web),
  otomatis di-downscale ke JPEG ≤512px (`src/lib/image.ts`).
- Migration **v3** `media-table`: tabel `media` (SyncEntity) menyimpan byte gambar
  base64 terpisah; `products.image_path` hanya menyimpan ref `media://<id>`.
- Alasan desain: `outbox` menyalin seluruh row produk tiap edit — menaruh base64 di
  produk akan membengkakkan payload tiap ganti harga/stok. Media terpisah → gambar
  hanya sekali masuk outbox, edit produk tetap ringan. Dedup via hash SHA-256.
- `remote_url` disiapkan untuk swap ke object storage saat cloud POSIR aktif (tanpa ubah core).
- UI: kartu foto + preview di form produk, thumbnail di daftar produk, tombol
  **Kategori** berlabel (menggantikan ikon polos) agar kelola kategori lebih terlihat.
- Smoke test diperluas: upload foto, verifikasi `media` + `outbox` media insert, dan
  bukti edit harga tidak menyeret base64 ke payload / tidak menambah media.

### Added — Logo toko & splash screen
- **Logo toko** dapat di-set di Profil Toko (setelan). Disimpan lewat tabel `media`
  yang sama (PNG ≤256px agar transparansi terjaga), `settings.store_logo` menyimpan
  ref `media://<id>`.
- Logo tampil **live** di header Home & splash begitu diganti — Home, Setelan, dan
  splash berbagi cache `mediaStore` singleton, jadi update ref langsung ter-render.
- **Splash screen in-app** (`SplashScreen.vue`) tampil ~1.5s saat boot lalu fade-out;
  bukan splash native (itu Phase 7). **Default mati**, bisa diaktifkan & pilih latar:
  **Brand** (gradient primary, default), **Terang**, atau **Gelap**.
- Setelan baru: `settings.splash_enabled` (default OFF) & `settings.splash_bg`
  (default `brand`).

### Direncanakan
- Phase 6: Aktivasi kontrak sync POSIR (REST/JWT) + plugin printer thermal.

## [0.1.0] — Phase 0 & 1

### Added — Phase 0 (Fondasi)
- Scaffold Vue 3 + Vite + TypeScript + Tailwind v4 + shadcn-vue + Capacitor 8.
- Layer DB SQLite offline-first: `@capacitor-community/sqlite` (Android) +
  `jeep-sqlite`/`sql.js` wasm (web dev), lewat satu wrapper `Db`.
- Skema lengkap **sync-ready** semua tabel (products, categories, cashier_sessions,
  sales, sale_items, cashflow_categories, cashflow_entries, settings) + infra sync
  (`outbox`, `sync_state`, `schema_migrations`).
- `BaseRepository` generik: CRUD otomatis menulis `outbox` + set `dirty` dalam satu transaksi.
- Interface sync inert (`AuthProvider`/`SyncAdapter`/`SyncEngine`) siap POSIR (REST/JWT).
- Capability registry + `WebPreviewPrinter` (cetak struk via dialog browser).
- Home launcher (grid menu ala referensi), bottom nav, halaman setelan (profil,
  toggle login default OFF, tema gelap), halaman printer (test print).

### Added — Phase 1 (Manajemen Produk)
- CRUD produk: nama, kategori, harga jual/modal, SKU, barcode, stok opsional, status aktif.
- Kelola kategori (tambah, rename, hapus).
- Daftar produk dengan pencarian + filter kategori.

### Verified
- Smoke test end-to-end (Playwright): boot DB, seed, CRUD, `dirty` flag, pencatatan
  `outbox`, persistensi setelah reload, dan soft delete — **semua lulus**.

### Notes
- v1 DB `no-encryption`; keamanan lewat PIN app-level (Phase 5).
- `sql.js` di-pin ke 1.11.0 agar cocok dengan wasm yang diharapkan `jeep-sqlite` 2.8.
