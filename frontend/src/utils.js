export function formatBytes(bytes) {
  if (!bytes) return '0 B'
  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  const i = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1)
  const value = bytes / Math.pow(1024, i)
  return `${value.toLocaleString('id-ID', { maximumFractionDigits: i === 0 ? 0 : 1 })} ${units[i]}`
}

export function formatDate(value) {
  if (!value) return '-'
  const d = new Date(value.replace(' ', 'T'))
  if (Number.isNaN(d.getTime())) return value
  return d.toLocaleString('id-ID', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

export function formatDay(value) {
  if (!value) return '-'
  const d = new Date(value.slice(0, 10) + 'T00:00:00')
  if (Number.isNaN(d.getTime())) return value
  return d.toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' })
}

export const VISIBILITY = {
  private: { label: 'Private', hint: 'Hanya Anda (dan admin department Anda)' },
  department: { label: 'Department', hint: 'Semua anggota department Anda' },
  shared: { label: 'Dibagikan', hint: 'Department atau user tertentu yang Anda pilih' },
  public: { label: 'Publik', hint: 'Semua user di aplikasi ini' },
}

export function timeAgo(value) {
  if (!value) return ''
  const d = new Date(value.replace(' ', 'T'))
  const s = Math.round((Date.now() - d.getTime()) / 1000)
  if (s < 60) return 'baru saja'
  if (s < 3600) return `${Math.floor(s / 60)} menit lalu`
  if (s < 86400) return `${Math.floor(s / 3600)} jam lalu`
  if (s < 7 * 86400) return `${Math.floor(s / 86400)} hari lalu`
  return formatDate(value)
}

// Warna folder (kunci disimpan di server, hex hanya untuk tampilan).
export const FOLDER_COLORS = {
  manila: { label: 'Manila', hex: '#e2ae3a' },
  teal: { label: 'Teal', hex: '#0b6e69' },
  blue: { label: 'Biru', hex: '#2f6fd6' },
  green: { label: 'Hijau', hex: '#2e8b57' },
  red: { label: 'Merah', hex: '#c9372c' },
  orange: { label: 'Oranye', hex: '#e07a1f' },
  purple: { label: 'Ungu', hex: '#7a4fc4' },
  gray: { label: 'Abu-abu', hex: '#6c7a91' },
}
export const folderHex = (f) => (FOLDER_COLORS[f?.color] || FOLDER_COLORS.manila).hex

export const ROLES = {
  super_admin: 'Super Admin',
  dept_admin: 'Admin Department',
  user: 'User',
}
