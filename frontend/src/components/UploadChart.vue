<script setup>
// Grafik batang aktivitas upload: tooltip saat hover/fokus, garis rata-rata,
// label nilai tertinggi, navigasi panah kiri/kanan, dan tampilan tabel.
import { computed, ref, watch } from 'vue'
import { formatBytes } from '../utils.js'
import { niceMax } from '../dashboardData.js'

const props = defineProps({
  buckets: { type: Array, required: true },
  metric: { type: String, required: true },
  unit: { type: String, required: true }, // hari | minggu | bulan
  showTable: { type: Boolean, default: false },
})

const active = ref(null)
const cols = ref([])
watch(() => [props.buckets, props.metric], () => (active.value = null))

const nf = (n) => n.toLocaleString('id-ID')
const fmt = (v) => (props.metric === 'bytes' ? formatBytes(v) : nf(v))
const fmtBoth = (b) => `${nf(b.count)} dokumen, ${formatBytes(b.bytes)}`

const scale = computed(() => {
  const vals = props.buckets.map((b) => b[props.metric])
  const top = niceMax(Math.max(0, ...vals), props.metric)
  const sum = vals.reduce((s, v) => s + v, 0)
  const avg = vals.length ? sum / vals.length : 0
  const maxVal = Math.max(...vals)
  return {
    top,
    ticks: [top, top / 2, 0],
    avg,
    avgPct: (avg / top) * 100,
    maxIdx: maxVal > 0 ? vals.lastIndexOf(maxVal) : -1,
  }
})

const pct = (b) => (b[props.metric] / scale.value.top) * 100
const avgText = computed(() => {
  const a = scale.value.avg
  const v = props.metric === 'bytes' ? formatBytes(Math.round(a)) : a.toLocaleString('id-ID', { maximumFractionDigits: a < 10 ? 1 : 0 })
  return `rata-rata ${v}/${props.unit}`
})

function onKey(e, i) {
  const n = props.buckets.length
  let j = null
  if (e.key === 'ArrowRight') j = Math.min(n - 1, i + 1)
  else if (e.key === 'ArrowLeft') j = Math.max(0, i - 1)
  else if (e.key === 'Home') j = 0
  else if (e.key === 'End') j = n - 1
  if (j === null) return
  e.preventDefault()
  cols.value[j]?.focus()
}

const tipStyle = computed(() => {
  const i = active.value
  if (i === null) return null
  const n = props.buckets.length
  const left = ((i + 0.5) / n) * 100
  // Di dekat tepi, tooltip digeser ke dalam supaya tidak terpotong.
  const shift = left < 18 ? '0%' : left > 82 ? '-100%' : '-50%'
  return { left: `${left}%`, bottom: `calc(${Math.max(pct(props.buckets[i]), 0)}% + 12px)`, transform: `translateX(${shift})` }
})
</script>

<template>
  <div v-if="!showTable" class="uc" @mouseleave="active = null">
    <div v-if="scale.avg > 0" class="uc-legend"><i aria-hidden="true"></i>{{ avgText }}</div>
    <div class="uc-plot">
      <div class="uc-grid" aria-hidden="true">
        <div v-for="t in scale.ticks" :key="t" class="uc-tick" :style="{ bottom: (t / scale.top) * 100 + '%' }">
          <span>{{ fmt(t) }}</span>
        </div>
        <div v-if="scale.avg > 0" class="uc-avg" :style="{ bottom: scale.avgPct + '%' }"></div>
      </div>

      <div class="uc-cols" role="list" :aria-label="`Upload per ${unit}`">
        <div
          v-for="(b, i) in buckets"
          :key="b.key"
          :ref="(el) => (cols[i] = el)"
          class="uc-col"
          :class="{ on: active === i, dim: active !== null && active !== i }"
          role="listitem"
          tabindex="0"
          :aria-label="`${b.tip}: ${fmtBoth(b)}`"
          @mouseenter="active = i"
          @focus="active = i"
          @blur="active = null"
          @keydown="onKey($event, i)"
        >
          <div class="uc-bar" :style="{ height: pct(b) + '%' }">
            <span v-if="i === scale.maxIdx && active === null" class="uc-peak">{{ fmt(b[metric]) }}</span>
          </div>
        </div>
      </div>

      <div v-if="active !== null" class="uc-tip" :style="tipStyle" role="status">
        <strong>{{ fmt(buckets[active][metric]) }}</strong>
        <span v-if="metric === 'bytes'">{{ nf(buckets[active].count) }} dokumen</span>
        <span v-else>{{ formatBytes(buckets[active].bytes) }}</span>
        <small>{{ buckets[active].tip }}</small>
      </div>
    </div>
    <div class="uc-x" aria-hidden="true">
      <span v-for="b in buckets" :key="b.key"><template v-if="b.showLabel"><em v-if="b.wd" class="uc-wd">{{ b.wd }}</em>{{ b.label }}</template></span>
    </div>
  </div>

  <div v-else class="uc-table-wrap">
    <table class="uc-table">
      <thead><tr><th>Periode</th><th class="num">Dokumen</th><th class="num">Ukuran</th></tr></thead>
      <tbody>
        <tr v-for="b in [...buckets].reverse()" :key="b.key">
          <td>{{ b.tip }}</td>
          <td class="num">{{ nf(b.count) }}</td>
          <td class="num">{{ formatBytes(b.bytes) }}</td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
