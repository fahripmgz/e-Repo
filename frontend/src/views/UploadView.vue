<script setup>
import { uploadMessage } from '../scanStatus.js'
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, uploadDocument } from '../api.js'
import { formatBytes } from '../utils.js'
import { toast } from '../toast.js'
import AccessEditor from '../components/AccessEditor.vue'

const router = useRouter()
const route = useRoute()

// Lokasi tujuan (dikirim dari halaman Folder Dokumen). Tanpa query = root department sendiri.
const target = {
  space: route.query.space === 'personal' ? 'personal' : 'department',
  department_id: route.query.department_id || '',
  folder_id: route.query.folder_id || '',
  label: route.query.label || '',
}
const fromExplorer = !!route.query.space
const rules = ref(null)
const file = ref(null)
const fileError = ref('')
const dragging = ref(false)
const title = ref('')
const description = ref('')
const access = ref({
  // Di folder department, default terlihat oleh anggota department; di Folder Saya default private.
  visibility: fromExplorer && target.space === 'department' ? 'department' : 'private',
  allow_download: true,
  shares: [],
  notify: true,
  note: '',
})
const errors = ref({})
const formError = ref('')
const progress = ref(0)
// File sudah terkirim seluruhnya, server sedang memindai dengan antivirus.
const scanning = computed(() => busy.value && progress.value >= 100 && !!rules.value?.antivirus)
const busy = ref(false)

const accept = computed(() => (rules.value?.allowed_extensions || []).map((e) => '.' + e).join(','))

onMounted(async () => {
  try {
    rules.value = (await api('/upload-rules')).data
  } catch (e) {
    formError.value = e.message
  }
})

function pick(f) {
  fileError.value = ''
  if (!f) return
  const ext = (f.name.split('.').pop() || '').toLowerCase()
  // Validasi di browser hanya untuk kenyamanan; server tetap memeriksa ulang.
  if (rules.value && !rules.value.allowed_extensions.includes(ext)) {
    fileError.value = `Tipe .${ext} tidak diizinkan.`
    return
  }
  if (rules.value && f.size > rules.value.max_bytes) {
    fileError.value = `Ukuran ${formatBytes(f.size)} melebihi batas ${rules.value.max_mb} MB.`
    return
  }
  file.value = f
  if (!title.value) title.value = f.name.replace(/\.[^.]+$/, '')
}

function onDrop(e) {
  dragging.value = false
  pick(e.dataTransfer.files[0])
}

function explorerQuery() {
  return {
    space: target.space,
    dept: target.department_id || undefined,
    folder: target.folder_id || undefined,
  }
}

async function submit() {
  errors.value = {}
  formError.value = ''
  if (!file.value) {
    fileError.value = 'Pilih file terlebih dahulu.'
    return
  }
  const fd = new FormData()
  fd.append('file', file.value)
  fd.append('title', title.value)
  fd.append('description', description.value)
  fd.append('visibility', access.value.visibility)
  fd.append('allow_download', access.value.allow_download ? '1' : '0')
  fd.append('shares', JSON.stringify(access.value.shares))
  fd.append('notify', access.value.notify ? '1' : '0')
  fd.append('note', access.value.note || '')
  fd.append('space', target.space)
  if (target.department_id) fd.append('department_id', target.department_id)
  if (target.folder_id) fd.append('folder_id', target.folder_id)

  busy.value = true
  progress.value = 0
  try {
    const res = await uploadDocument(fd, (p) => (progress.value = p))
    toast(uploadMessage(res.data.scan))
    if (fromExplorer) router.push({ name: 'explorer', query: explorerQuery() })
    else router.push(`/documents/${res.data.id}`)
  } catch (e) {
    errors.value = e.errors || {}
    if (errors.value.file) fileError.value = errors.value.file
    formError.value = e.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="page narrow">
    <header class="page-head">
      <div>
        <h1>Upload Dokumen</h1>
        <p v-if="rules" class="muted">
          Maksimal <strong>{{ rules.max_mb }} MB</strong> per file
          <span v-if="rules.source === 'department'">(batas khusus department Anda)</span>.
          Tipe yang diizinkan: {{ rules.allowed_extensions.join(', ') }}.
        </p>
        <p class="location-line">
          Disimpan ke: <strong>{{ target.label || (target.space === 'personal' ? 'Folder Saya' : 'Folder department (utama)') }}</strong>
        </p>
      </div>
    </header>

    <form class="card form" @submit.prevent="submit">
      <div v-if="formError" class="alert error">{{ formError }}</div>

      <label
        class="dropzone"
        :class="{ dragging, filled: file }"
        @dragover.prevent="dragging = true"
        @dragleave.prevent="dragging = false"
        @drop.prevent="onDrop"
      >
        <input type="file" :accept="accept" hidden @change="pick($event.target.files[0]); $event.target.value = ''" />
        <template v-if="file">
          <strong>{{ file.name }}</strong>
          <span class="muted">{{ formatBytes(file.size) }} · klik untuk mengganti</span>
        </template>
        <template v-else>
          <strong>Tarik file ke sini</strong>
          <span class="muted">atau klik untuk memilih file</span>
        </template>
      </label>
      <p v-if="fileError" class="field-error">{{ fileError }}</p>

      <label>
        Judul dokumen
        <input v-model="title" maxlength="200" required />
        <span v-if="errors.title" class="field-error">{{ errors.title }}</span>
      </label>

      <label>
        <span>Deskripsi <span class="muted">(opsional)</span></span>
        <textarea v-model="description" rows="3" maxlength="2000"></textarea>
      </label>

      <AccessEditor v-model="access" :error="errors.shares || errors.visibility" />

      <div v-if="busy" class="progress" :class="{ scanning: scanning }">
        <div :style="{ width: progress + '%' }"></div>
        <span>{{ scanning ? 'Memindai virus…' : progress + '%' }}</span>
      </div>

      <div class="form-actions">
        <router-link :to="fromExplorer ? { name: 'explorer', query: explorerQuery() } : '/explorer'" class="btn">Batal</router-link>
        <button class="btn primary" :disabled="busy">{{ busy ? (scanning ? 'Memindai virus…' : 'Mengunggah…') : 'Upload' }}</button>
      </div>
    </form>
  </div>
</template>
