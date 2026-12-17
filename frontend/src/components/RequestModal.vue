<script>
let directoryCache = null
</script>

<script setup>
// Form "Minta dokumen" ke seorang user atau sebuah department.
import { computed, onMounted, ref } from 'vue'
import { api } from '../api.js'
import { session } from '../store.js'
import { toast } from '../toast.js'
import Modal from './Modal.vue'

const emit = defineEmits(['close', 'sent'])

const directory = ref({ departments: [], users: [] })
const targetType = ref('department')
const targetId = ref('')
const userFilter = ref('')
const title = ref('')
const message = ref('')
const permission = ref('download')
const dueDate = ref('')
const errors = ref({})
const busy = ref(false)

const today = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10)

onMounted(async () => {
  directoryCache ??= api('/directory').catch((e) => {
    directoryCache = null
    throw e
  })
  try {
    directory.value = await directoryCache
  } catch (e) {
    errors.value = { general: e.message }
  }
})

const users = computed(() => {
  const q = userFilter.value.trim().toLowerCase()
  return directory.value.users
    .filter((u) => u.id !== session.user?.id)
    .filter((u) => !q || u.name.toLowerCase().includes(q) || u.department_name.toLowerCase().includes(q))
})

function switchType(t) {
  targetType.value = t
  targetId.value = ''
}

async function submit() {
  errors.value = {}
  if (!targetId.value) {
    errors.value = { target_id: targetType.value === 'user' ? 'Pilih user tujuan.' : 'Pilih department tujuan.' }
    return
  }
  busy.value = true
  try {
    await api('/requests', {
      method: 'POST',
      body: {
        kind: 'new',
        target_type: targetType.value,
        target_id: Number(targetId.value),
        title: title.value,
        message: message.value,
        permission: permission.value,
        due_date: dueDate.value,
      },
    })
    toast('Permintaan terkirim.')
    emit('sent')
    emit('close')
  } catch (e) {
    errors.value = e.errors || { general: e.message }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Modal title="Minta dokumen" @close="emit('close')">
    <form id="request-form" class="form" @submit.prevent="submit">
      <div class="field">
        <span class="field-label">Minta ke</span>
        <div class="segmented">
          <button type="button" :class="{ active: targetType === 'department' }" @click="switchType('department')">Department</button>
          <button type="button" :class="{ active: targetType === 'user' }" @click="switchType('user')">User tertentu</button>
        </div>
      </div>

      <label v-if="targetType === 'department'">
        Department
        <select v-model="targetId" required>
          <option value="" disabled>Pilih department</option>
          <option v-for="d in directory.departments" :key="d.id" :value="d.id">{{ d.name }} ({{ d.code }})</option>
        </select>
        <small class="muted">Semua anggota department ini bisa memproses permintaan Anda.</small>
      </label>
      <label v-else>
        User
        <input v-model="userFilter" type="search" placeholder="Cari nama atau department" />
        <select v-model="targetId" size="5" required class="list-select">
          <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}, {{ u.department_name }}</option>
        </select>
      </label>
      <small v-if="errors.target_id" class="field-error">{{ errors.target_id }}</small>

      <label>
        Dokumen yang diminta
        <input v-model="title" maxlength="200" required placeholder="Contoh: Laporan stok gudang November 2026" />
        <small v-if="errors.title" class="field-error">{{ errors.title }}</small>
      </label>

      <label>
        <span>Pesan <span class="muted">(opsional)</span></span>
        <textarea v-model="message" rows="3" maxlength="1000" placeholder="Untuk keperluan apa, format yang dibutuhkan, dll."></textarea>
      </label>

      <div class="grid-2">
        <label>
          Izin yang diminta
          <select v-model="permission">
            <option value="download">Lihat dan unduh</option>
            <option value="view">Lihat saja</option>
          </select>
        </label>
        <label>
          <span>Batas waktu <span class="muted">(opsional)</span></span>
          <input v-model="dueDate" type="date" :min="today" />
          <small v-if="errors.due_date" class="field-error">{{ errors.due_date }}</small>
        </label>
      </div>

      <p v-if="errors.general" class="alert error">{{ errors.general }}</p>
    </form>
    <template #footer>
      <button class="btn" @click="emit('close')">Batal</button>
      <button class="btn primary" form="request-form" :disabled="busy">{{ busy ? 'Mengirim…' : 'Kirim permintaan' }}</button>
    </template>
  </Modal>
</template>
