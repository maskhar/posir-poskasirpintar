# Administrasi pengguna dan toko

## Hak akses dan tampilan

- Hanya Superadmin dapat membuka `/admin/pengguna` dan `/admin/toko/{id}`.
- Pengguna ditampilkan sebagai **Owner → toko/cabang → Kasir**. Kasir pada lebih dari satu toko tetap satu akun, tetapi terlihat di setiap toko terkait. Toko arsip tetap terlihat sebagai data audit. Pencarian mencakup nama/email Owner, nama toko, serta nama/email Kasir.
- Superadmin dapat membuat akun Owner dan toko pertamanya. Owner membuat akun Kasir melalui `toko/anggota`; email yang sudah terdaftar tidak ditautkan otomatis ke toko lain.
- Owner dapat mengubah nama, nomor telepon, foto, dan password sementara Kasir yang hanya memiliki akses aktif ke toko ini. Foto profil disimpan privat sebagai milik akun, bukan sebagai media katalog. Owner tidak dapat mengubah akun Owner, Superadmin, atau Kasir yang dipakai di beberapa toko aktif; perubahan identitas global seperti itu harus melibatkan pemilik akun/platform.
- Foto katalog dan produk toko terlihat di detail toko Superadmin. Bukti pembayaran tetap privat untuk Owner yang berwenang: jangan menampilkan URL atau file bukti pembayaran di panel lintas toko.

## Siklus akun

- **Cabut akses toko**: lepas Kasir dari satu toko dan cabut role toko tersebut; akun, transaksi, dan akses toko lain tetap ada. Jangan gunakan tindakan ini untuk Owner.
- **Nonaktifkan akun**: bukan penghapusan fisik. Login ditolak, token API dan sesi web dicabut. Transaksi, identitas pelaku, media, serta relasi ke toko arsip tetap tersimpan. Superadmin tidak dapat menonaktifkan akunnya sendiri atau Superadmin aktif terakhir.
- Owner yang masih memiliki toko aktif, serta pengguna yang masih menjadi anggota toko aktif, harus memindahkan kepemilikan/mencabut akses atau mengarsipkan toko terlebih dahulu. Relasi historis pada toko arsip tidak menghalangi penonaktifan.
- **Aktifkan kembali**: mengizinkan login lagi, tanpa mengembalikan sesi/token lama.
- Login akun lama tidak pernah membuat toko atau menaikkan Kasir menjadi Owner secara otomatis. Akun tanpa akses toko aktif masuk ke `/toko/tidak-aktif` di web; API Android mengembalikan `stores: []` dan `current_store_id: null`. APK harus menahan transaksi selama belum ada toko aktif. Superadmin tanpa toko langsung masuk dashboard platform.
- Bila `PUBLIC_REGISTRATION_ENABLED=true`, akun lama yang **aktif**, sudah menyelesaikan onboarding, tidak wajib mengganti password, bukan Superadmin, dan **tidak mempunyai keanggotaan toko aktif** dapat memilih **Buat toko baru** di `/toko/tidak-aktif` atau memanggil `POST /api/v1/stores` secara sadar. Toko baru kosong, memiliki ID baru, dan menempatkan akun tersebut sebagai Owner toko baru saja; alamat opsional. Ini berlaku juga untuk bekas Kasir yang sudah kehilangan seluruh keanggotaan aktif, **bukan** Kasir yang masih mempunyai akses toko. Toko lama yang diarsipkan tetap tidak dapat diakses atau menerima sync. Jika pendaftaran publik dimatikan, alur mandiri ini ditutup dan pengguna perlu meminta bantuan Superadmin. Registrasi publik baru membuat akun `pending`; toko pertamanya baru dibuat saat onboarding selesai.
- **Ubah password sendiri**: memerlukan password saat ini; token Android dan sesi perangkat lain dicabut.
- **Reset password akun lain via email**: Superadmin meminta tautan sekali pakai dikirim ke email pemilik akun aktif. Password lama tidak dapat dilihat; tautan mengikuti masa berlaku serta throttle broker Laravel. Token/sesi lama dicabut saat password berhasil diganti. Jangan pernah menyalin token reset ke panel atau grup chat.
- **Password sementara diatur Superadmin**: Superadmin memvalidasi password akunnya sendiri, menentukan password sementara minimal 12 karakter dan konfirmasi, lalu menyalin tampilan sekali pakai setelah berhasil disimpan dan membagikannya sendiri melalui saluran privat terpisah. Password sementara hanya tersimpan pada memori halaman sampai ditutup/ditinggalkan; aplikasi tidak mengirim password plaintext lewat email, tidak menampilkan password lama, dan tidak menyimpan password sementara dalam log. Token/sesi akun target dicabut, dan pengguna wajib mengubah password pada login berikutnya sebelum mengakses POS/API biasa. Perubahan password oleh Owner atas Kasir mengikuti kewajiban serupa.

## Pengiriman tautan reset

Mailer default `log` tidak mengirim email nyata; tombol reset menampilkan kesalahan konfigurasi dan **tidak** mengklaim tautan terkirim. Untuk deployment Compose, isi file environment privat yang digunakan dengan nilai sesuai penyedia SMTP:

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME=akun-smtp
MAIL_PASSWORD=rahasia-smtp
MAIL_FROM_ADDRESS=noreply@carubra.com
MAIL_FROM_NAME="POSIR - POS Kasir Pintar"
```

Ganti seluruh contoh dengan kredensial milik penyedia. Gunakan `MAIL_SCHEME=smtps` bila penyedia mensyaratkan TLS implisit (umumnya port 465); port 587 lazimnya STARTTLS. Jangan commit file environment atau mengungkap password lewat log. Compose meneruskan nilai tersebut ke container `app`. Uji pengiriman ke alamat yang Anda kuasai sebelum dipakai staf. Status diterima penyedia belum membuktikan email tiba di kotak masuk.

## Arsip dan mulai dari awal

1. Pastikan semua APK kasir selesai sinkron. Periksa outbox, pembayaran pending, dan sengketa stok sebelum arsip. Backup konsisten database SQLite aktif dengan SQLite online backup API, serta backup volume gambar/media; verifikasi hasil backup. Jangan menyalin file SQLite aktif secara mentah atau menjalankan `docker compose down -v`.
2. Jika perlu mempertahankan toko tetap aktif dengan Owner baru, alihkan kepemilikan ke akun Owner aktif terlebih dahulu. Riwayat dan ID toko tetap sama; Owner lama kehilangan akses ke toko ini saja.
3. Arsipkan toko dengan konfirmasi. Data produk, transaksi, anggota, dan media tetap ada untuk audit, tetapi toko arsip tidak menerima transaksi/sync baru. Foto bukti pembayaran tidak menjadi publik.
4. Dari halaman toko arsip, buat **toko baru kosong**. Toko pengganti memakai ID baru. Hanya Owner dan Kasir yang dipilih diberi akses; katalog, stok, transaksi, dan media lama tidak disalin.
5. Konfigurasi APK agar memilih ID toko baru; lakukan sinkronisasi pertama sebelum transaksi. Outbox APK yang masih menunjuk ID toko lama **ditolak**, bukan dipindahkan diam-diam ke toko baru. Rekonsiliasi transaksi yang belum tersinkron sebelum arsip; jangan hapus data lokal APK sampai tuntas.

Reset dengan memakai ID toko lama tidak didukung: APK offline bisa mengirim ulang transaksi/produk lama dan mencemari toko yang baru direset. Arsip biasa tidak menghapus bukti atau histori; opsi penghapusan berisiko di bawah memakai alur terpisah.

## Hard reset dan hapus permanen (opsi berisiko)

Hard Reset membersihkan juga baris `modifier_groups`, `modifier_options`,
`product_modifier_groups`, `sale_refunds`, dan `legacy_sync_previews` dari
database toko lama. Karena ID lama hanya diarsipkan, proses ini tidak boleh
bergantung pada cascade saat toko dihapus. Foto serta pratinjau impor di
storage tetap dibersihkan khusus folder toko tersebut.

Kedua opsi berbeda dari **Arsipkan → Buat toko kosong** di atas. Arsip menyimpan histori. Hard reset dan hapus permanen menghapus data tenant dari database serta folder media tenant pada storage aktif. Operasi ini **tidak pernah** menghapus database platform penuh, akun pengguna, data toko lain, donasi, role platform, atau foto profil akun. Salinan backup eksternal dan cache/CDN dapat tetap menyimpan data sampai masa retensinya berakhir; jangan menjanjikan penghapusan dari seluruh backup tanpa kebijakan retensi terpisah.

- **Hard reset**: ID toko lama diarsipkan dan menjadi penanda audit kosong; transaksi, katalog, variasi dan opsi produk, stok, sesi, arus kas, bukti bayar, sinkronisasi server, pratinjau impor di database, keanggotaan/izin toko lama, file gambar katalog/bukti bayar, serta file pratinjau impor toko pada ID lama dibersihkan. Toko pengganti memakai **ID baru**, nama sama, Owner sama, dan seluruh anggota aktif dengan peran toko yang didukung (`owner`, `cashier`, serta `admin`/`employee` jika tersedia); data bisnis, stok, dan foto toko lama tidak disalin. Peran yang tidak dikenal membatalkan reset secara atomik; akun nonaktif atau tanpa keanggotaan tidak dipindahkan dan pointer toko lamanya dibersihkan. Foto profil milik akun tetap ada. Pratinjau impor file lama yang dibuat sebelum folder tenant diterapkan tidak dapat diatribusikan aman; file lama yang telah berumur 24 jam dibersihkan saat pembuatan pratinjau impor berikutnya, bukan dihapus massal atau otomatis tepat saat kedaluwarsa. Semua request API dengan ID toko lama ditolak. APK harus memilih ID baru melalui proses aman; outbox yang masih mengacu ID lama tidak boleh diubah menjadi ID baru.
- **Hapus permanen**: baris toko terpilih dan seluruh data tenant terkait dibuang. Akun Owner/Kasir tetap ada untuk toko lain; pengguna tanpa toko aktif masuk ke halaman status, bukan dibuatkan toko otomatis. Role toko di Spatie, file storage katalog `media/stores/{id}`, bukti privat `payment-evidence/stores/{id}`, dan file pratinjau impor baru `imports/stores/{id}` dibersihkan khusus ID tersebut. Pratinjau impor lama tanpa ID toko pada path tidak dihapus massal.
- Aksi hanya tersedia bagi Superadmin bila `STORE_DESTRUCTIVE_ACTIONS_ENABLED=true`. Sebelum mengaktifkan, buat **backup konsisten SQLite**, backup volume storage dan app key, cek integritas/arsip, lalu uji restore. Simpan referensi backup terverifikasi. UI/backend meminta nama toko dan frasa `RESET {id}` atau `HAPUS {id}` yang diketik sendiri, password Superadmin saat ini, alasan, referensi backup, serta persetujuan kehilangan data. Pembatasan laju mencegah percobaan berulang. Jangan mencoba aksi pada toko sungguhan untuk pengujian.
- File tidak dapat dihapus secara atomik dalam transaksi SQLite. Jika database sudah bersih namun penghapusan file gagal, status pembersihan tetap tercatat agar Superadmin dapat mengulang **hanya** folder tenant yang telah diidentifikasi; jangan menghapus seluruh volume storage atau folder profil pengguna.
- Periksa transaksi lokal dan outbox semua perangkat sebelum aksi. Permintaan lama yang belum sempat dikirim tidak dipindahkan otomatis ke toko baru. Pratinjau impor juga harus terikat ke ID toko semula dan tidak boleh diterapkan ke tenant pengganti.

## Hapus permanen akun pengguna (terpisah dari hapus toko)

Di `/admin/pengguna`, Superadmin dapat menghapus akun tanpa toko atau Owner beserta seluruh toko yang **dimilikinya**. Operasi ini menghapus akun target, sesi/token/password-reset, foto profil privat target, data bisnis dan folder tenant milik toko yang ikut dihapus. Anggota yang hanya terikat ke toko-toko tersebut ikut dihapus berikut foto profilnya. Anggota yang juga mempunyai toko/akses lain **tetap hidup**; toko lain dan transaksi keuangannya tetap ada, sementara referensi identitas pengguna yang terhapus pada data lintas toko dikosongkan. Donasi platform terkait dipertahankan tanpa nama/email/pesan penyumbang. Akun Superadmin, termasuk akun Superadmin yang sedang dipakai, tidak dapat dihapus melalui alur ini.

1. Sebelum membuka aksi, selesaikan sinkronisasi semua APK terkait, inventarisasi toko/anggota, buat backup SQLite online dan volume storage serta app key, lalu uji restore. `backup_reference` yang diketik operator hanya catatan audit, **bukan pemeriksaan otomatis** keberadaan backup.
2. Buka pratinjau `GET /admin/pengguna/{user}/hapus-permanen/impact`. Periksa daftar toko milik target, anggota eksklusif yang ikut terhapus, anggota bersama yang tetap ada, keanggotaan lain, serta perkiraan baris/file. Pratinjau memberi `impact_fingerprint` terikat ke cakupan akun/toko/anggota. Bila cakupan berubah sebelum konfirmasi, backend menolak tindakan; muat ulang pratinjau dan isi ulang konfirmasi. Perubahan jumlah transaksi/file setelah pratinjau bukan janji snapshot data: hentikan aktivitas toko sebelum penghapusan.
3. `DELETE /admin/pengguna/{user}/hapus-permanen` memerlukan email target **persis**, frasa `HAPUS {userId}`, `impact_fingerprint` terbaru, password Superadmin saat ini, alasan minimal 10 karakter, referensi backup minimal 8 karakter, dan persetujuan eksplisit. Endpoint dibatasi laju serta hanya aktif saat `STORE_DESTRUCTIVE_ACTIONS_ENABLED=true`. Jangan menguji terhadap akun sungguhan.
4. Database dihapus dalam transaksi. File server dibersihkan sesudah commit; kegagalan file tercatat sebagai purge `pending` yang dapat diulang Superadmin dengan password saat ini lewat `POST /admin/pengguna/pembersihan/{purge}/ulangi`. Audit minimal menyimpan aktor, waktu, jumlah akun/toko, alasan, referensi backup, dan sidik target; daftar ID untuk pembersihan hanya disimpan sampai file selesai. Jangan menghapus seluruh volume storage.

Hapus server **tidak dapat** menghapus SQLite/outbox pada APK offline, cache CDN, atau backup eksternal. Token server lama dicabut dan toko lama tidak menerima sync; prosedur penanganan perangkat/backup tetap wajib. Akun yang masih hidup tetapi tidak memiliki toko aktif dapat memilih membuat toko **baru** melalui alur pemulihan di atas jika memenuhi syarat; data toko terhapus tidak dikembalikan.
