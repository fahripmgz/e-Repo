<script setup>
// Memenuhi permintaan: bagikan dokumen yang sudah ada (atau unggah baru) ke peminta.
import { onMounted, ref, watch } from 'vue'
import { api, uploadDocument } from '../api.js'
import { formatBytes, formatDay } from '../utils.js'
import { toast } from '../toast.js'
import Modal from './Modal.vue'

const props = defineProps({ request: { type: Object, required: true } })
const emit = defineEmits(['close', 'done'])

const isAccess = props.request.kind === 'access'
const mode = ref('pick')
const q = ref('')
const docs = ref([])
const loadingDocs = ref(false)
const selected = ref(null)
const file = ref(null)
const progress = ref(0)
const permission = ref(isAccess ? 'download' : props.request.permission)
const note = ref('')
const error = ref('')
const busy = ref(false)

let searchTimer = null
async function search() {
  loadingDocs.value = true
  try {
    const res = await api('/documents', { query: { scope: 'manageable', q: q.value.trim(), per_page: 8 } })
    docs.value = res.data
  } catch (e) {
    error.value = e.message
  } finally {
    loadingDocs.value = false
  }
}
watch(q, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(search, 300)
})
onMounted(() => {
  if (!isAccess) search()
})

function onFile(e) {
  file.value = e.target.files[0] || null
}

async function submit() {
  error.value = ''
  busy.value = true
  try {
    let documentId = isAccess ? props.request.document.id : selected.value
    if (!isAccess && mode.value === 'upload') {
      if (!file.value) throw new Error('Pilih file yang akan diunggah.')
      const fd = new FormData()
      fd.append('file', file.value)
      fd.append('title', props.request.title)
      fd.append('visibility', 'private')
      fd.append('space', 'personal')
      const up = await uploadDocument(fd, (p) => (progress.value = p))
      documentId = up.data.id
    }
    if (!documentId) throw new Error('Pilih dokumen yang akan diberikan.')
    await api(`/requests/${props.request.id}/fulfill`, {
      method: 'POST',
      body: { document_id: documentId, permission: permission.value, note: note.value },
    })
    toast(`Dokumen dibagikan ke ${props.request.requester.name}.`)
    emit('done')
    emit('close')
  } catch (e) {
    error.value = e.errors ? Object.values(e.errors).join(' ') : e.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Modal :title="isAccess ? 'Beri izin unduh' : 'Penuhi permintaan'" @close="emit('close')">
    <form id="fulfill-form" class="form" @submit.prevent="submit">
      <div class="request-recap">
        <strong>{{ request.title }}</strong>
        <small class="muted block">
          Dari {{ request.requester.name }}, {{ request.requester.department }}
          <template v-if="request.due_date">. Batas {{ formatDay(request.due_date) }}</template>
        </small>
        <p v-if="request.message" class="recap-msg">{{ request.message }}</p>
      </div>

      <template v-if="!isAccess">
        <div class="segmented">
          <button type="button" :class="{ active: mode === 'pick' }" @click="mode = 'pick'">Pilih dokumen yang ada</button>
          <button type="button" :class="{ active: mode === 'upload' }" @click="mode = 'upload'">Unggah file baru</button>
        </div>

        <div v-if="mode === 'pick'" class="field">
          <input v-model="q" type="search" placeholder="Cari dokumen yang Anda kelola" aria-label="Cari dokumen" />
          <ul class="pick-list">
            <li v-if="loadingDocs && !docs.length" class="muted">Mencari…</li>
            <li v-else-if="!docs.length" class="muted">Tidak ada dokumen yang cocok. Coba kata lain, atau unggah file baru.</li>
            <li v-for="d in docs" :key="d.id">
              <label class="pick-item" :class="{ active: selected === d.id }">
                <input v-model="selected" type="radio" name="doc" :value="d.id" />
                <span class="ext">{{ d.extension }}</span>
                <span class="grow">
                  <strong>{{ d.title }}</strong>
                  <small class="muted block">{{ d.department.name }}, {{ formatBytes(d.size_bytes) }}</small>
                </span>
              </label>
            </li>
          </ul>
        </div>
        <label v-else>
          File
          <input type="file" @change="onFile" />
          <small class="muted">Disimpan di Folder Saya sebagai dokumen privat, lalu dibagikan hanya ke peminta.</small>
          <progress v-if="busy && progress" :value="progress" max="100"></progress>
        </label>
      </template>
      <div v-else class="attach-line">
        <span class="ext">doc</span>
        <span class="grow"><strong>{{ request.document?.title }}</strong></span>
      </div>

      <label>
        Izin untuk {{ request.requester.name }}
        <select v-model="permission">
          <option value="download">Lihat dan unduh</option>
          <option value="view">Lihat saja</option>
        </select>
        <small class="muted">Akses ini bisa dicabut kapan saja dari halaman detail dokumen.</small>
      </label>
      <label>
        <span>Catatan untuk peminta <span class="muted">(opsional)</span></span>
        <textarea v-model="note" rows="2" maxlength="1000"></textarea>
      </label>
      <p v-if="error" class="alert error">{{ error }}</p>
    </form>
    <template #footer>
      <button class="btn" @click="emit('close')">Batal</button>
      <button class="btn primary" form="fulfill-form" :disabled="busy">{{ busy ? 'Memproses…' : 'Bagikan ke peminta' }}</button>
    </template>
  </Modal>
</template>
