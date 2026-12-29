<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../api.js'
import { session, hasRole } from '../store.js'
import { formatBytes, formatDate } from '../utils.js'
import { toastError } from '../toast.js'
import Icon from '../components/Icon.vue'
import VisibilityBadge from '../components/VisibilityBadge.vue'

const router = useRouter()
const d = ref(null)
const isSuper = hasRole('super_admin')

onMounted(async () => {
  try {
    d.value = await api('/dashboard')
  } catch (e) {
    toastError(e)
  }
})

const greeting = computed(() => {
  const h = new Date().getHours()
  if (h < 11) return 'Selamat pagi'
  if (h < 15) return 'Selamat siang'
  if (h < 18) return 'Selamat sore'
  return 'Selamat malam'
})
const today = new Date().toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
const firstName = computed(() => session.user.name.split(' ')[0])
const nf = (n) => n.toLocaleString('id-ID')

// ---------------- grafik aktivitas upload (30 hari)
const W = 640
const H = 200
const PAD = { l: 28, r: 8, t: 12, b: 26 }
const hover = ref(null)

const chart = computed(() => {
  const days = d.value?.activity || []
  const max = Math.max(1, ...days.map((x) => x.count))
  const niceMax = max <= 4 ? 4 : Math.ceil(max / 4) * 4
  const innerW = W - PAD.l - PAD.r
  const innerH = H - PAD.t - PAD.b
  const step = innerW / Math.max(1, days.length)
  const barW = Math.max(4, step - 4)
  return {
    niceMax,
    ticks: [0, niceMax / 2, niceMax].map((v) => ({ v, y: PAD.t + innerH - (v / niceMax) * innerH })),
    bars: days.map((x, i) => {
      const h = (x.count / niceMax) * innerH
      return {
        ...x,
        x: PAD.l + i * step + (step - barW) / 2,
        hitX: PAD.l + i * step,
        step,
        y: PAD.t + innerH - h,
        w: barW,
        h,
        label: (days.length - 1 - i) % 7 === 0,
      }
    }),
    baseY: PAD.t + innerH,
  }
})
const total30 = computed(() => (d.value?.activity || []).reduce((s, x) => s + x.count, 0))

function barPath(b) {
  if (b.h <= 0) return ''
  const r = Math.min(4, b.h, b.w / 2)
  const { x, y, w, h } = b
  return `M${x},${y + h}V${y + r}Q${x},${y} ${x + r},${y}H${x + w - r}Q${x + w},${y} ${x + w},${y + r}V${y + h}Z`
}
const shortDate = (iso) => new Date(iso + 'T00:00:00').toLocaleDateString('id-ID', { day: 'numeric', month: 'short' })
const longDate = (iso) => new Date(iso + 'T00:00:00').toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long' })

// ---------------- jenis file & lemari arsip
const typeMax = computed(() => Math.max(1, ...(d.value?.types || []).map((t) => t.count)))
const deptMax = computed(() => Math.max(1, ...(d.value?.departments || []).map((x) => x.bytes)))

function openDept(dep) {
  if (isSuper) router.push({ name: 'explorer', query: { space: 'department', dept: dep.id } })
  else if (dep.id === session.user.department.id) router.push({ name: 'explorer' })
  else router.push({ name: 'documents', query: { scope: 'accessible' } })
}
</script>

<template>
  <div class="page dash">
    <header class="dash-head">
      <div>
        <h1>{{ greeting }}, {{ firstName }}</h1>
        <p class="muted">{{ today }}, {{ session.user.department.name }}</p>
      </div>
      <div class="head-actions">
        <router-link to="/explorer" class="btn"><Icon name="folder" /> Buka folder</router-link>
        <router-link to="/upload" class="btn primary"><Icon name="upload" /> Upload dokumen</router-link>
      </div>
    </header>

    <div v-if="!d" class="panel skeleton">Memuat ringkasan…</div>

    <template v-else>
      <!-- Angka utama -->
      <section class="figures panel" aria-label="Ringkasan">
        <div class="figure">
          <span class="fig-label">{{ d.scope === 'company' ? 'Dokumen di seluruh perusahaan' : 'Dokumen yang bisa Anda buka' }}</span>
          <strong class="fig-value">{{ nf(d.totals.documents) }}</strong>
        </div>
        <div class="figure">
          <span class="fig-label">Ukuran tersimpan</span>
          <strong class="fig-value">{{ formatBytes(d.totals.bytes) }}</strong>
        </div>
        <div class="figure">
          <span class="fig-label">Diunggah 30 hari terakhir</span>
          <strong class="fig-value">{{ nf(d.totals.recent) }}</strong>
        </div>
        <div class="figure">
          <template v-if="d.people">
            <span class="fig-label">{{ isSuper ? 'User aktif' : 'User aktif di department' }}</span>
            <strong class="fig-value">{{ nf(d.people.active) }}<small> dari {{ nf(d.people.total) }}</small></strong>
          </template>
          <template v-else>
            <span class="fig-label">Dokumen milik Anda</span>
            <strong class="fig-value">{{ nf(d.totals.mine) }}</strong>
          </template>
        </div>
      </section>

      <div class="dash-grid">
        <!-- Aktivitas -->
        <section class="panel chart-panel">
          <header class="panel-head">
            <h2>Aktivitas upload</h2>
            <span class="muted">{{ nf(total30) }} dokumen dalam 30 hari</span>
          </header>
          <div class="chart-wrap" @mouseleave="hover = null">
            <svg :viewBox="`0 0 ${W} ${H}`" class="bar-chart" role="img" :aria-label="`Jumlah upload per hari, total ${total30} dalam 30 hari`">
              <g class="grid">
                <template v-for="t in chart.ticks" :key="t.v">
                  <line :x1="PAD.l" :x2="W - PAD.r" :y1="t.y" :y2="t.y" />
                  <text :x="PAD.l - 8" :y="t.y + 4" text-anchor="end">{{ t.v }}</text>
                </template>
              </g>
              <g>
                <path v-for="b in chart.bars" :key="b.date" :d="barPath(b)" class="bar" :class="{ dim: hover && hover.date !== b.date }" />
              </g>
              <g class="xlabels">
                <text v-for="b in chart.bars.filter((x) => x.label)" :key="'l' + b.date" :x="b.x + b.w / 2" :y="H - 6" text-anchor="middle">
                  {{ shortDate(b.date) }}
                </text>
              </g>
              <rect
                v-for="b in chart.bars"
                :key="'h' + b.date"
                :x="b.hitX"
                :y="PAD.t"
                :width="b.step"
                :height="chart.baseY - PAD.t"
                fill="transparent"
                @mouseenter="hover = b"
              />
            </svg>
            <div
              v-if="hover"
              class="chart-tip"
              :style="{ left: ((hover.x + hover.w / 2) / W) * 100 + '%', top: (Math.min(hover.y, chart.baseY - 10) / H) * 100 + '%' }"
            >
              <strong>{{ hover.count }} dokumen</strong>
              <span>{{ longDate(hover.date) }}</span>
            </div>
          </div>
        </section>

        <!-- Jenis file -->
        <section class="panel">
          <header class="panel-head"><h2>Jenis file</h2></header>
          <p v-if="!d.types.length" class="muted pad">Belum ada dokumen.</p>
          <ul class="hbars">
            <li v-for="t in d.types" :key="t.extension" :title="`${t.count} file, ${formatBytes(t.bytes)}`">
              <span class="ext">{{ t.extension }}</span>
              <span class="hbar-track"><i :style="{ width: (t.count / typeMax) * 100 + '%' }"></i></span>
              <span class="num">{{ nf(t.count) }}</span>
            </li>
          </ul>
        </section>

        <!-- Lemari arsip -->
        <section class="panel cabinet-panel">
          <header class="panel-head">
            <h2>Lemari arsip</h2>
            <span class="muted">{{ isSuper ? 'Isi tiap department' : 'Dokumen yang bisa Anda buka, per department' }}</span>
          </header>
          <p v-if="!d.departments.length" class="muted pad">Belum ada dokumen.</p>
          <ul class="cabinet">
            <li v-for="dep in d.departments" :key="dep.id">
              <button class="drawer" @click="openDept(dep)">
                <span class="drawer-tab">{{ dep.code }}</span>
                <span class="drawer-body">
                  <span class="drawer-name">{{ dep.name }}</span>
                  <span class="drawer-meta">
                    {{ nf(dep.count) }} dokumen<template v-if="dep.folders !== null">, {{ nf(dep.folders) }} folder, {{ nf(dep.users) }} user</template>
                  </span>
                  <span class="drawer-fill"><i :style="{ width: Math.max(dep.bytes ? 2 : 0, (dep.bytes / deptMax) * 100) + '%' }"></i></span>
                </span>
                <span class="drawer-size">{{ formatBytes(dep.bytes) }}</span>
              </button>
            </li>
          </ul>
        </section>

        <!-- Terbaru -->
        <section class="panel">
          <header class="panel-head">
            <h2>Baru diunggah</h2>
            <router-link to="/documents" class="muted small-link">Lihat semua</router-link>
          </header>
          <div v-if="!d.recent.length" class="empty-cta">
            <p>Belum ada dokumen yang bisa Anda buka.</p>
            <router-link to="/upload" class="btn primary sm">Upload dokumen pertama</router-link>
          </div>
          <ul class="recent">
            <li v-for="doc in d.recent" :key="doc.id">
              <router-link :to="`/documents/${doc.id}`" class="recent-item">
                <span class="ext">{{ doc.extension }}</span>
                <span class="recent-text">
                  <strong>{{ doc.title }}</strong>
                  <small class="muted">{{ doc.owner.name }}, {{ formatDate(doc.created_at) }}</small>
                </span>
                <VisibilityBadge :value="doc.visibility" />
                  <span v-if="doc.scan?.status === 'infected'" class="badge quarantine">Karantina</span>
              </router-link>
            </li>
          </ul>
        </section>
      </div>
    </template>
  </div>
</template>
