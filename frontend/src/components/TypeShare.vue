<script setup>
// Komposisi jenis file: satu batang bersegmen + daftar berlabel. Hover/fokus pada
// baris menyorot segmennya (dan sebaliknya).
import { ref } from 'vue'
import { formatBytes } from '../utils.js'

const props = defineProps({
  items: { type: Array, required: true },
  metric: { type: String, required: true },
})
const active = ref(null)
const nf = (n) => n.toLocaleString('id-ID')
const fmt = (f) => (props.metric === 'bytes' ? formatBytes(f.bytes) : `${nf(f.count)} file`)
const pctText = (s) => (s > 0 && s < 0.01 ? '<1%' : `${Math.round(s * 100)}%`)
</script>

<template>
  <div class="ts" @mouseleave="active = null">
    <div class="ts-bar" aria-hidden="true">
      <i
        v-for="f in items"
        :key="f.id"
        :class="{ dim: active && active !== f.id }"
        :style="{ flexGrow: Math.max(f.share, 0.004), background: f.color }"
        @mouseenter="active = f.id"
      ></i>
    </div>
    <ul class="ts-list">
      <li
        v-for="f in items"
        :key="f.id"
        tabindex="0"
        :class="{ dim: active && active !== f.id, on: active === f.id }"
        :title="f.id === 'other' ? 'Termasuk: ' + f.extList : f.extList"
        @mouseenter="active = f.id"
        @focus="active = f.id"
        @blur="active = null"
      >
        <span class="ts-key" :style="{ background: f.color }"></span>
        <span class="ts-name">
          {{ f.label }}
          <small v-if="active === f.id" class="muted">{{ f.extList }}</small>
        </span>
        <span class="ts-val">{{ fmt(f) }}</span>
        <span class="ts-pct">{{ pctText(f.share) }}</span>
      </li>
    </ul>
  </div>
</template>
