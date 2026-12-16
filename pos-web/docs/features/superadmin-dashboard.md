# Dashboard Operasional Superadmin

Versi fitur: **POSIR Web 0.3.0** (terpisah dari versi APK Android).

## Ringkasan dashboard

Dashboard `/admin` menampilkan:

- Diagnostik respons aplikasi, query database, dan konfigurasi storage media.
- Jumlah owner, outlet aktif/arsip, grant manual aktif/kedaluwarsa, slot outlet,
  dan grant yang akan berakhir dalam 30 hari.
- Akun yang onboarding-nya tertunda atau belum memiliki akses outlet aktif.
- Aktivitas Superadmin terbaru.

Angka grant adalah hak akses manual, bukan bukti pembayaran. Pemeriksaan backend
berdasarkan respons aplikasi yang memuat dashboard; endpoint API tidak diuji
secara terpisah. Storage remote hanya diperiksa kelengkapan konfigurasinya,
bukan konektivitas aktual karena pemeriksaan tidak menulis file. Dashboard ini
bukan pemantauan eksternal dan tidak dapat menggantikan pemeriksaan ketika
database atau sesi aplikasi tidak tersedia.

## Pencarian global

Pencarian mencakup nama/email pengguna serta nama outlet/pemilik. Istilah harus
berisi 2–100 karakter, hasil dibatasi maksimal 8 pengguna dan 8 outlet, dan
endpoint dibatasi 30 permintaan per menit. Respons hanya mengirim field yang
dibutuhkan layar; pencarian memerlukan autentikasi Superadmin.

## Aktivitas Superadmin

Feed mulai merekam setelah POSIR Web 0.3.0 aktif. Feed ini mencatat mutasi
Superadmin yang dinilai berhasil dan ekspor data toko/donasi. Body request,
query, IP, email, dan kredensial tidak disimpan. Riwayat aktivitas lama tidak
diimpor ke tabel baru.

Penyimpanan audit bersifat best-effort agar kegagalan mencatat tidak mengubah
hasil mutasi yang sudah selesai. Pembatasan update/delete berlaku pada jalur
Eloquent aplikasi, bukan perlindungan terhadap operator database atau SQL
langsung; feed ini bukan audit trail tahan manipulasi/compliance-grade.
