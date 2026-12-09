import { ApiError } from '@/services/api/client'

/** Turn store-entry failures into actionable messages while preserving safe server detail. */
export function describeStoreSelectionError(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.status === 401) return 'Sesi login sudah berakhir. Keluar lalu login kembali.'
    if (error.status === 403) return 'Akun ini tidak memiliki akses aktif ke toko tersebut. Muat ulang daftar toko atau hubungi Owner.'
    if (error.status === 404) return 'Backend belum menyediakan endpoint pemilihan toko. Minta pengelola memperbarui service backend.'
    if (error.status === 0) return 'Server tidak dapat dijangkau. Periksa koneksi internet lalu coba kembali.'
    return error.message
  }

  return error instanceof Error
    ? `Toko belum berhasil dibuka: ${error.message}`
    : 'Toko belum berhasil dibuka. Periksa koneksi lalu coba kembali.'
}
