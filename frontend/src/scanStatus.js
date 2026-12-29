// Teks status antivirus yang dipakai di halaman upload, panel upload explorer, dan detail dokumen.
export const SCAN_LABEL = {
  clean: 'Aman dari virus',
  pending: 'Menunggu scan antivirus',
  unscanned: 'Belum pernah discan',
  infected: 'Dikarantina',
}

/** Pesan setelah upload berhasil, sesuai hasil scan yang benar-benar terjadi. */
export function uploadMessage(scan) {
  if (scan?.status === 'clean') return 'Dokumen berhasil diunggah dan aman dari virus.'
  if (scan?.status === 'pending') return 'Dokumen berhasil diunggah. Scan antivirus menyusul begitu pemindai tersedia.'
  return 'Dokumen berhasil diunggah.'
}
