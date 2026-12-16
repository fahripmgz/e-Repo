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

export const VISIBILITY = {
  private: { label: 'Private', hint: 'Hanya Anda (dan admin department Anda)' },
  department: { label: 'Department', hint: 'Semua anggota department Anda' },
  shared: { label: 'Dibagikan', hint: 'Department atau user tertentu yang Anda pilih' },
  public: { label: 'Publik', hint: 'Semua user di aplikasi ini' },
}

export const ROLES = {
  super_admin: 'Super Admin',
  dept_admin: 'Admin Department',
  user: 'User',
}
