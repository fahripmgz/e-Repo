<script setup>
// Daftar permintaan dokumen: masuk (untuk diproses) atau keluar (yang saya minta).
import { onMounted, ref, watch } from 'vue'
import { api } from '../api.js'
import { refreshUnread } from '../notifications.js'
import { formatDate, formatDay, timeAgo } from '../utils.js'
import { toast, toastError } from '../toast.js'
import FulfillModal from './FulfillModal.vue'
import PromptModal from './PromptModal.vue'

const props = defineProps({ box: { type: String, required: true } })
const emit = defineEmits(['changed'])

const status = ref('open')
const items = ref([])
const loading = ref(false)
const fulfilling = ref(null)
const rejecting = ref(null)

const STATUS = {
  open: { label: 'Menunggu', cls: 'st-open' },
  fulfilled: { label: 'Dipenuhi', cls: 'st-done' },
  rejected: { label: 'Ditolak', cls: 'st-rejected' },
  cancelled: { label: 'Dibatalkan', cls: 'st-cancelled' },
}

async function load() {
  loading.value = true
  try {
    items.value = (await api('/requests', { query: { box: props.box, status: status.value } })).data
  } catch (e) {
    toastError(e)
  } finally {
    loading.value = false
  }
}

function changed() {
  load()
  refreshUnread()
  emit('changed')
}

async function reject(note) {
  const r = rejecting.value
  rejecting.value = null
  try {
    await api(`/requests/${r.id}/reject`, { method: 'POST', body: { note } })
    toast('Permintaan ditolak.')
    changed()
  } catch (e) {
    toastError(e)
  }
}

async function cancel(r) {
  if (!confirm(`Batalkan permintaan "${r.title}"?`)) return
  try {
    await api(`/requests/${r.id}/cancel`, { method: 'POST' })
    toast('Permintaan dibatalkan.')
    changed()
  } catch (e) {
    toastError(e)
  }
}

function metaLine(r) {
  const who = props.box === 'incoming'
    ? `Dari ${r.requester.name} (${r.requester.department})` + (r.target.type === 'department' ? `, ke department ${r.target.name}` : '')
    : `Ke ${r.target.name}` + (r.target.type === 'department' ? ' (semua anggota department)' : '')
  return `${who}. Izin: ${r.permission === 'download' ? 'lihat dan unduh' : 'lihat saja'}`
}

function overdue(r) {
  return r.status === 'open' && r.due_date && r.due_date < new Date().toISOString().slice(0, 10)
}

watch(() => props.box, () => {
  status.value = 'open'
  load()
})
watch(status, load)
onMounted(load)
defineExpose({ load })
</script>

<template>
  <div>
    <div class="subfilter">
      <button :class="{ active: status === 'open' }" @click="status = 'open'">Menunggu</button>
      <button :class="{ active: status === 'closed' }" @click="status = 'closed'">Selesai</button>
      <button :class="{ active: status === 'all' }" @click="status = 'all'">Semua</button>
    </div>

    <div class="card inbox">
      <p v-if="loading && !items.length" class="empty">Memuat…</p>
      <div v-else-if="!items.length" class="empty">
        <template v-if="box === 'incoming'">
          {{ status === 'open' ? 'Tidak ada permintaan yang menunggu Anda.' : 'Belum ada permintaan yang selesai.' }}
        </template>
        <template v-else>
          {{ status === 'open' ? 'Anda tidak punya permintaan yang sedang menunggu. Pakai "Minta dokumen" untuk meminta ke user atau department lain.' : 'Belum ada permintaan yang selesai.' }}
        </template>
      </div>
      <ul v-else class="request-list">
        <li v-for="r in items" :key="r.id" :class="{ closed: r.status !== 'open' }">
          <div class="req-main">
            <div class="req-top">
              <span class="badge plain">{{ r.kind === 'access' ? 'Izin unduh' : 'Dokumen baru' }}</span>
              <span class="req-status" :class="STATUS[r.status].cls">{{ STATUS[r.status].label }}</span>
              <small class="muted" :title="formatDate(r.created_at)">{{ timeAgo(r.created_at) }}</small>
            </div>
            <strong class="req-title">
              <router-link v-if="r.kind === 'access' && r.document" :to="`/documents/${r.document.id}`">{{ r.title }}</router-link>
              <template v-else>{{ r.title }}</template>
            </strong>
            <span class="req-meta">
              {{ metaLine(r) }}<template v-if="r.due_date">. <span :class="{ overdue: overdue(r) }">Batas {{ formatDay(r.due_date) }}</span></template>
            </span>
            <p v-if="r.message" class="req-msg">{{ r.message }}</p>
            <p v-if="r.status === 'fulfilled'" class="req-result ok">
              Dipenuhi oleh {{ r.handled_by }}:
              <router-link v-if="r.fulfilled_document" :to="`/documents/${r.fulfilled_document.id}`">{{ r.fulfilled_document.title }}</router-link>
              <template v-if="r.response_note">. Catatan: {{ r.response_note }}</template>
            </p>
            <p v-else-if="r.status === 'rejected'" class="req-result no">
              Ditolak oleh {{ r.handled_by }}<template v-if="r.response_note">: {{ r.response_note }}</template>
            </p>
          </div>
          <div class="req-actions">
            <template v-if="r.can_handle">
              <button class="btn primary sm" @click="fulfilling = r">{{ r.kind === 'access' ? 'Beri izin' : 'Penuhi' }}</button>
              <button class="btn sm" @click="rejecting = r">Tolak</button>
            </template>
            <button v-if="r.can_cancel" class="btn sm" @click="cancel(r)">Batalkan</button>
          </div>
        </li>
      </ul>
    </div>

    <FulfillModal v-if="fulfilling" :request="fulfilling" @close="fulfilling = null" @done="changed" />
    <PromptModal
      v-if="rejecting"
      title="Tolak permintaan"
      label="Alasan (dikirim ke peminta)"
      confirm-text="Tolak permintaan"
      :maxlength="1000"
      @close="rejecting = null"
      @submit="reject"
    />
  </div>
</template>
