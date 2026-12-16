# Data Toko di Panel Superadmin

Versi fitur: **POSIR Web 0.3.0** (terpisah dari versi APK Android).

## Impor

Di halaman detail toko (`/admin/toko/{id}`), Superadmin memilih dataset dan
mengunduh template CSV atau mengunggah CSV/XLSX. Sistem membuat pratinjau terlebih dahulu; belum ada data
yang berubah sampai Superadmin menekan tombol terapkan.

Pratinjau dan konfirmasi diikat ke akun Superadmin, dataset, ID toko, serta
identitas tenant saat pratinjau dibuat. Toko arsip, toko yang berubah setelah
reset, token toko lain, dan pratinjau kedaluwarsa ditolak. Target toko hanya
berasal dari route toko yang dibuka, bukan input form. Perubahan produk/kategori
melewati jalur tulis sinkron POS yang sama dengan perubahan dashboard.

Dataset yang dapat diimpor mengikuti importer aktif: produk, kategori, arus
kas, dan stok opname. Kolom dan validasi mengikuti template/aturan importer
yang sudah ada. Impor produk saat ini tidak menyertakan gambar atau variasi;
produk baru memerlukan SKU atau barcode dan kategori yang dirujuk harus sudah
ada. Impor arus kas menambahkan catatan baru, sehingga berkas yang sama jangan
diunggah dua kali. Data stok pada berkas hanya berlaku untuk toko yang dipilih.

## Laporan dan ekspor

Detail toko menampilkan laporan tenant terpilih: ringkasan periode, nilai per
hari, alokasi metode pembayaran, serta transaksi. Rentang laporan dapat
ditentukan dari tanggal; periode awal mengikuti bulan berjalan.

Ekspor seluruh data menghasilkan ZIP berisi CSV per tabel/dataset dan manifest
JSON. Query ekspor selalu dibatasi pada ID toko di rute. Berkas mencakup data
bisnis dan data laporan yang tersedia di schema, termasuk baris historis dengan
penanda hapus jika diekspor oleh controller. `media.csv` dapat memuat data
gambar base64 yang ada di database; file gambar katalog juga disertakan bila
ditemukan di storage terkonfigurasi dan dicatat di manifest. URL remote tidak
diambil secara bebas. `legacy_sync_previews` memuat snapshot pemulihan toko.
Bukti foto pembayaran dan metadata verifikasinya tidak disertakan karena
bersifat privat.

Ekspor ditujukan untuk backup/analisis, bukan mekanisme restore otomatis.
Hanya Superadmin dapat memakai endpoint ini. Ekspor di-throttle dan tidak
mengubah database toko. Simpan berkas hasil ekspor di lokasi aman karena data
transaksi dapat memuat informasi operasional toko.
