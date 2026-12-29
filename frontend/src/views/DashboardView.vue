<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../api.js'
import { session, hasRole } from '../store.js'
import { formatBytes, formatDate } from '../utils.js'
import { toastError } from '../toast.js'
import Icon from '../components/Icon.vue'
import VisibilityBadge from '../components/VisibilityBadge.vue'
import UploadChart from '../components/UploadChart.vue'
import TypeShare from '../components/TypeShare.vue'
import { PERIODS, METRICS, indexUploads, buildPeriod, families, delta } from '../dashboardData.js'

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

// ---------------- filter periode & metrik (berlaku untuk bagian "Aktivitas upload" di bawahnya)
function stored(key, allowed, fallback) {
  try {
    const v = localStorage.getItem(key)
    return allowed.includes(v) ? v : fallback
  } catch {
    return fallback
  }
}
const period = ref(stored('dash-period', PERIODS.map((p) => p.id), '30d'))
const metric = ref(stored('dash-metric', METRICS.map((m) => m.id), 'count'))
const showTable = ref(false)
watch([period, metric], () => {
  try {
    localStorage.setItem('dash-period', period.value)
    localStorage.setItem('dash-metric', metric.value)
  } catch {
    /* penyimpanan browser tidak tersedia */
  }
})

const byDay = computed(() => indexUploads(d.value?.uploads))
const periodInfo = computed(() => PERIODS.find((p) => p.id === period.value))
const series = computed(() => (d.value ? buildPeriod(byDay.value, d.value.today, period.value) : null))
const change = computed(() => series.value && delta(series.value.current[metric.value], series.value.previous[metric.value]))
const typeItems = computed(() => (series.value ? families(series.value.current.ext, metric.value) : []))
const todayCount = computed(() => byDay.value[d.value?.today]?.count || 0)
const fmtMetric = (v) => (metric.value === 'bytes' ? formatBytes(v) : nf(v))

// ---------------- jenis file & lemari arsip
const deptMax = computed(() => Math.max(1, ...(d.value?.departments || []).map((x) => x.bytes)))
const deptTotal = computed(() => (d.value?.departments || []).reduce((s, x) => s + x.bytes, 0))
const sharePct = (b) => (deptTotal.value ? Math.round((b / deptTotal.value) * 100) : 0)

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
      <!-- Angka utama: kondisi saat ini -->
      <section class="kpis" aria-label="Ringkasan saat ini">
        <div class="kpi">
          <span class="kpi-icon"><Icon name="file" /></span>
          <span class="fig-label">{{ d.scope === 'company' ? 'Dokumen di seluruh perusahaan' : 'Dokumen yang bisa Anda buka' }}</span>
          <strong class="fig-value">{{ nf(d.totals.documents) }}</strong>
        </div>
        <div class="kpi">
          <span class="kpi-icon"><Icon name="building" /></span>
          <span class="fig-label">Ukuran tersimpan</span>
          <strong class="fig-value">{{ formatBytes(d.totals.bytes) }}</strong>
        </div>
        <div class="kpi">
          <template v-if="d.people">
            <span class="kpi-icon"><Icon name="users" /></span>
            <span class="fig-label">{{ isSuper ? 'User aktif' : 'User aktif di department' }}</span>
            <strong class="fig-value">{{ nf(d.people.active) }}<small> dari {{ nf(d.people.total) }}</small></strong>
          </template>
          <template v-else>
            <span class="kpi-icon"><Icon name="user" /></span>
            <span class="fig-label">Dokumen milik Anda</span>
            <strong class="fig-value">{{ nf(d.totals.mine) }}</strong>
          </template>
        </div>
        <div class="kpi">
          <span class="kpi-icon"><Icon name="upload" /></span>
          <span class="fig-label">Diunggah hari ini</span>
          <strong class="fig-value">{{ nf(todayCount) }}</strong>
        </div>
      </section>

      <!-- Filter: satu baris, berlaku untuk Aktivitas upload & Jenis file -->
      <div class="dash-filters" role="group" aria-label="Filter aktivitas upload">
        <div class="seg" role="radiogroup" aria-label="Periode">
          <button v-for="p in PERIODS" :key="p.id" role="radio" :aria-checked="period === p.id" :class="{ on: period === p.id }" @click="period = p.id">{{ p.label }}</button>
        </div>
        <div class="seg" role="radiogroup" aria-label="Ukuran yang ditampilkan">
          <button v-for="m in METRICS" :key="m.id" role="radio" :aria-checked="metric === m.id" :class="{ on: metric === m.id }" @click="metric = m.id">{{ m.label }}</button>
        </div>
      </div>

      <div class="dash-grid">
        <!-- Aktivitas -->
        <section class="panel chart-panel">
          <header class="activity-head">
            <div>
              <h2>Aktivitas upload</h2>
              <p class="activity-sum">
                <strong>{{ fmtMetric(series.current[metric]) }}</strong>
                <span class="muted">{{ metric === 'bytes' ? 'diunggah' : 'dokumen' }} dalam {{ periodInfo.label }} terakhir</span>
              </p>
              <p class="delta" :class="'delta-' + change.kind">
                <span aria-hidden="true">{{ change.kind === 'up' ? '▲' : change.kind === 'down' ? '▼' : change.kind === 'new' ? '●' : '=' }}</span>
                <template v-if="change.kind === 'new'">Belum ada upload pada {{ periodInfo.prevLabel }}</template>
                <template v-else-if="change.kind === 'flat'">Sama dengan {{ periodInfo.prevLabel }}</template>
                <template v-else>{{ change.text }} dibanding {{ periodInfo.prevLabel }} ({{ fmtMetric(series.previous[metric]) }})</template>
              </p>
            </div>
            <button class="btn sm" :aria-pressed="showTable" @click="showTable = !showTable">{{ showTable ? 'Grafik' : 'Tabel' }}</button>
          </header>
          <UploadChart :buckets="series.buckets" :metric="metric" :unit="periodInfo.unit" :show-table="showTable" />
        </section>

        <!-- Jenis file -->
        <section class="panel">
          <header class="panel-head">
            <h2>Jenis file</h2>
            <span class="muted">{{ periodInfo.label }} terakhir</span>
          </header>
          <p v-if="!typeItems.length" class="muted pad">Belum ada upload dalam {{ periodInfo.label }} terakhir.</p>
          <TypeShare v-else :items="typeItems" :metric="metric" />
        </section>

        <!-- Lemari arsip -->
        <section class="panel cabinet-panel">
          <header class="panel-head">
            <h2>Lemari arsip</h2>
            <span class="muted">{{ isSuper ? 'Isi tiap department saat ini' : 'Dokumen yang bisa Anda buka, per department' }}</span>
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
                <span class="drawer-size">{{ formatBytes(dep.bytes) }}<small>{{ sharePct(dep.bytes) }}% dari total</small></span>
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
                <span class="recent-badges">
                  <VisibilityBadge :value="doc.visibility" />
                  <span v-if="doc.scan?.status === 'infected'" class="badge quarantine">Karantina</span>
                </span>
              </router-link>
            </li>
          </ul>
        </section>
      </div>
    </template>
  </div>
</template>
