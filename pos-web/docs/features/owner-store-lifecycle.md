# Siklus hidup outlet oleh Owner

Pengaturan Outlet menyediakan tiga operasi Owner: reset laporan, hard reset, dan hapus outlet permanen. Semua operasi memakai `App\Actions\Store\RotateStore` agar ID outlet lama diarsipkan dan antrean sinkronisasi perangkat lama ditolak.

## Pengamanan

- Aksi tetap nonaktif kecuali operator mengaktifkan `STORE_DESTRUCTIVE_ACTIONS_ENABLED=true` setelah membuat serta memverifikasi backup database dan storage di luar aplikasi.
- Owner harus mengetik nama outlet, frasa tindakan yang menyertakan ID outlet, password Owner saat ini, alasan, referensi backup, dan persetujuan irreversibel.
- Server mengambil hitungan dampak, mengikat konfirmasi ke hash hitungan itu, mengunci outlet dan akun, lalu memeriksa ulang Owner, status akun, password, nama outlet, dan dampak sebelum perubahan.
- Penghapusan outlet terakhir dari Owner diblokir. Akun tidak ikut dihapus; hubungi Superadmin untuk pemulihan/penghapusan akun.
- `store_lifecycle_purges` mencatat pelaku, alasan, referensi backup, ID lama/pengganti, serta status pembersihan storage.

## Operasi

- **Reset laporan** mengarsipkan ID lama, membuat ID outlet pengganti, memindahkan katalog dengan ID yang sama (termasuk stok, variasi, voucher, kategori, pengaturan struk/QRIS, serta media), menghapus transaksi/sesi/void/refund/arus kas dari outlet aktif, dan membersihkan bukti pembayaran serta pratinjau impor. Gambar katalog/QRIS/logo disalin ke direktori ID baru sebelum database diubah; kegagalan salin membatalkan transaksi database.
- **Hard reset** mengarsipkan ID lama dan membuat outlet pengganti dengan nama serta anggota aktif yang sama, tetapi menghapus katalog, stok, variasi, media, transaksi, konfigurasi outlet, dan data tenant lain.
- **Hapus outlet permanen** menghapus outlet dan data tenantnya; akun Owner, anggota sebagai akun, outlet lain, dan backup tidak ikut terhapus.

Sesudah reset, Owner memilih outlet pengganti lagi. Pembersihan file setelah commit memiliki status audit tersendiri; bila tertunda, Superadmin perlu menindaklanjuti Purge ID.
