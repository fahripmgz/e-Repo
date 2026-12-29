// Mengolah data upload dashboard (dari /api/dashboard → uploads) menjadi periode,
// kelompok batang grafik, perbandingan dengan periode sebelumnya, dan jenis file.

export const PERIODS = [
  { id: '7d', label: '7 hari', prevLabel: '7 hari sebelumnya', unit: 'hari' },
  { id: '30d', label: '30 hari', prevLabel: '30 hari sebelumnya', unit: 'hari' },
  { id: '90d', label: '90 hari', prevLabel: '90 hari sebelumnya', unit: 'minggu' },
  { id: '12m', label: '12 bulan', prevLabel: '12 bulan sebelumnya', unit: 'bulan' },
]

export const METRICS = [
  { id: 'count', label: 'Jumlah dokumen' },
  { id: 'bytes', label: 'Ukuran' },
]

// Warna jenis file: maksimal 4 warna + abu-abu untuk "Lainnya". Empat warna ini lolos uji
// buta warna untuk SEMUA pasangan (validate_palette --pairs all), jadi warna tetap mengikuti
// jenis file, bukan urutannya. Kuning di bawah 3:1 kontras: label & angka selalu tampil di daftar.
export const FAMILIES = [
  { id: 'pdf', label: 'PDF', color: '#ec4647', exts: ['pdf'] },
  { id: 'word', label: 'Word', color: '#257de0', exts: ['doc', 'docx'] },
  { id: 'excel', label: 'Excel & CSV', color: '#008a17', exts: ['xls', 'xlsx', 'csv'] },
  { id: 'image', label: 'Gambar', color: '#f2a600', exts: ['jpg', 'jpeg', 'png', 'gif', 'webp'] },
  { id: 'other', label: 'Lainnya', color: '#a3acb9', exts: [] },
]
const FAMILY_OF = Object.fromEntries(FAMILIES.flatMap((f) => f.exts.map((e) => [e, f.id])))

const DAY = 86400000
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des']
const MONTHS_LONG = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember']
const DAYS = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab']
const DAYS_LONG = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu']

// Tanggal sebagai UTC tengah malam: aman dari pergeseran zona waktu & jam musim panas.
const parse = (iso) => Date.UTC(+iso.slice(0, 4), +iso.slice(5, 7) - 1, +iso.slice(8, 10))
const iso = (t) => new Date(t).toISOString().slice(0, 10)
const dm = (t) => { const d = new Date(t); return `${d.getUTCDate()} ${MONTHS[d.getUTCMonth()]}` }

/** Indeks harian: { 'YYYY-MM-DD': { count, bytes, ext: { pdf: {count, bytes} } } } */
export function indexUploads(rows) {
  const byDay = {}
  for (const [day, ext, count, bytes] of rows || []) {
    const e = (byDay[day] ??= { count: 0, bytes: 0, ext: {} })
    e.count += count
    e.bytes += bytes
    const x = (e.ext[ext] ??= { count: 0, bytes: 0 })
    x.count += count
    x.bytes += bytes
  }
  return byDay
}

function sumRange(byDay, start, end) {
  // start & end: timestamp UTC (inklusif)
  const out = { count: 0, bytes: 0, ext: {} }
  for (let t = start; t <= end; t += DAY) {
    const e = byDay[iso(t)]
    if (!e) continue
    out.count += e.count
    out.bytes += e.bytes
    for (const [k, v] of Object.entries(e.ext)) {
      const x = (out.ext[k] ??= { count: 0, bytes: 0 })
      x.count += v.count
      x.bytes += v.bytes
    }
  }
  return out
}

/** Kelompok batang untuk periode terpilih, plus total periode ini & sebelumnya. */
export function buildPeriod(byDay, todayIso, periodId) {
  const today = parse(todayIso)
  const buckets = []

  if (periodId === '12m') {
    const d = new Date(today)
    const y = d.getUTCFullYear()
    const m = d.getUTCMonth()
    for (let i = 11; i >= 0; i--) {
      const start = Date.UTC(y, m - i, 1)
      const endMonth = Date.UTC(y, m - i + 1, 1) - DAY
      const end = Math.min(endMonth, today)
      const sd = new Date(start)
      buckets.push({
        key: iso(start), start, end,
        label: MONTHS[sd.getUTCMonth()],
        tip: `${MONTHS_LONG[sd.getUTCMonth()]} ${sd.getUTCFullYear()}${end < endMonth ? ' (sampai hari ini)' : ''}`,
        showLabel: true,
      })
    }
    const first = buckets[0].start
    const prevStart = Date.UTC(new Date(first).getUTCFullYear() - 1, new Date(first).getUTCMonth(), 1)
    return finish(byDay, buckets, prevStart, first - DAY)
  }

  const days = periodId === '7d' ? 7 : periodId === '30d' ? 30 : 91
  const size = periodId === '90d' ? 7 : 1
  const n = days / size
  for (let i = n - 1; i >= 0; i--) {
    const end = today - i * size * DAY
    const start = end - (size - 1) * DAY
    const sd = new Date(start)
    buckets.push({
      key: iso(start), start, end,
      label: size === 1 ? (periodId === '7d' ? String(sd.getUTCDate()) : dm(start)) : dm(start),
      wd: periodId === '7d' ? DAYS[sd.getUTCDay()] : null,
      tip: size === 1
        ? `${DAYS_LONG[sd.getUTCDay()]}, ${sd.getUTCDate()} ${MONTHS_LONG[sd.getUTCMonth()]} ${sd.getUTCFullYear()}`
        : `${dm(start)} – ${dm(end)} ${new Date(end).getUTCFullYear()}`,
      // Label sumbu X jarang-jarang supaya tidak bertumpuk; selalu ada label di batang terakhir.
      showLabel: periodId === '7d' || (periodId === '30d' ? i % 7 === 0 : i % 2 === 0),
    })
  }
  const first = buckets[0].start
  return finish(byDay, buckets, first - days * DAY, first - DAY)
}

function finish(byDay, buckets, prevStart, prevEnd) {
  for (const b of buckets) Object.assign(b, sumRange(byDay, b.start, b.end))
  const current = sumRange(byDay, buckets[0].start, buckets[buckets.length - 1].end)
  const previous = sumRange(byDay, prevStart, prevEnd)
  return { buckets, current, previous }
}

/** Jenis file dalam periode, dikelompokkan per keluarga, diurutkan menurut metrik. */
export function families(extTotals, metric) {
  const map = Object.fromEntries(FAMILIES.map((f) => [f.id, { ...f, count: 0, bytes: 0, members: {} }]))
  for (const [ext, v] of Object.entries(extTotals || {})) {
    const f = map[FAMILY_OF[ext] || 'other']
    f.count += v.count
    f.bytes += v.bytes
    f.members[ext] = (f.members[ext] || 0) + v.count
  }
  const total = Object.values(map).reduce((s, f) => s + f[metric], 0)
  return Object.values(map)
    .filter((f) => f.count > 0)
    // "Lainnya" selalu paling akhir; sisanya dari yang terbesar.
    .sort((a, b) => (a.id === 'other') - (b.id === 'other') || b[metric] - a[metric])
    .map((f) => ({ ...f, share: total ? f[metric] / total : 0, extList: Object.keys(f.members).sort().join(', ') }))
}

/** Batas atas sumbu Y yang "rapi", dengan tick tengah yang juga rapi. */
export function niceMax(v, metric) {
  if (v <= 0) return metric === 'count' ? 4 : 1024 * 1024
  if (metric === 'count' && v <= 4) return 4
  const mag = Math.pow(10, Math.floor(Math.log10(v)))
  const steps = metric === 'count' ? [2, 4, 6, 8, 10] : [1, 2, 2.5, 5, 10]
  for (const s of steps) if (s * mag >= v) return s * mag
  return 10 * mag
}

/** Perubahan dibanding periode sebelumnya. */
export function delta(cur, prev) {
  if (prev === 0 && cur === 0) return { kind: 'flat', text: 'sama' }
  if (prev === 0) return { kind: 'new', text: 'baru ada' }
  const pct = Math.round(((cur - prev) / prev) * 100)
  if (pct === 0) return { kind: 'flat', text: 'sama' }
  // Lonjakan besar lebih mudah dibaca sebagai kelipatan ("5× lipat") daripada "+400%".
  if (pct >= 300) return { kind: 'up', text: `${(cur / prev).toLocaleString('id-ID', { maximumFractionDigits: cur / prev < 10 ? 1 : 0 })}× lipat` }
  return { kind: pct > 0 ? 'up' : 'down', text: `${pct > 0 ? '+' : ''}${pct}%` }
}
