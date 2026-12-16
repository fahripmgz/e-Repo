<script setup>
import { onMounted, ref } from 'vue'
import { api } from '../../api.js'
import { formatBytes } from '../../utils.js'
import { toast, toastError } from '../../toast.js'
import Modal from '../../components/Modal.vue'

const rows = ref([])
const editing = ref(null)
const errors = ref({})
const busy = ref(false)

async function load() {
  try {
    rows.value = (await api('/departments')).data
  } catch (e) {
    toastError(e)
  }
}

function open(d = null) {
  errors.value = {}
  editing.value = d
    ? { id: d.id, code: d.code, name: d.name, max_upload_mb: d.max_upload_mb ?? '' }
    : { id: null, code: '', name: '', max_upload_mb: '' }
}

async function save() {
  busy.value = true
  errors.value = {}
  const { id, ...body } = editing.value
  try {
    await api(id ? `/departments/${id}` : '/departments', { method: id ? 'PUT' : 'POST', body })
    toast(id ? 'Department diperbarui.' : 'Department ditambahkan.')
    editing.value = null
    load()
  } catch (e) {
    errors.value = e.errors || {}
    if (!Object.keys(errors.value).length) toastError(e)
  } finally {
    busy.value = false
  }
}

async function remove(d) {
  if (!confirm(`Hapus department "${d.name}"?`)) return
  try {
    await api(`/departments/${d.id}`, { method: 'DELETE' })
    toast('Department dihapus.')
    load()
  } catch (e) {
    toastError(e)
  }
}

onMounted(load)
</script>

<template>
  <div class="page">
    <header class="page-head">
      <div>
        <h1>Department</h1>
        <p class="muted">Batas upload per department menggantikan batas global. Kosongkan untuk mengikuti batas global.</p>
      </div>
      <button class="btn primary" @click="open()">+ Tambah Department</button>
    </header>

    <div class="card table-wrap">
      <table>
        <thead>
          <tr>
            <th>Kode</th><th>Nama</th><th class="num">User</th><th class="num">Dokumen</th>
            <th class="num">Storage</th><th>Batas Upload</th><th class="actions">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="d in rows" :key="d.id">
            <td><strong>{{ d.code }}</strong></td>
            <td>{{ d.name }}</td>
            <td class="num">{{ d.users_count }}</td>
            <td class="num">{{ d.documents_count }}</td>
            <td class="num">{{ formatBytes(d.storage_bytes) }}</td>
            <td>
              <span v-if="d.max_upload_mb">{{ d.max_upload_mb }} MB</span>
              <span v-else class="muted">Ikut global</span>
            </td>
            <td class="actions">
              <button class="btn sm" @click="open(d)">Ubah</button>
              <button class="btn sm danger" :disabled="d.users_count || d.documents_count" @click="remove(d)">Hapus</button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <Modal v-if="editing" :title="editing.id ? 'Ubah Department' : 'Tambah Department'" @close="editing = null">
      <form id="dept-form" class="form" @submit.prevent="save">
        <label>
          <span>Kode <span class="muted">(mis. HRD, FIN)</span></span>
          <input v-model="editing.code" maxlength="20" required @input="editing.code = editing.code.toUpperCase()" />
          <span v-if="errors.code" class="field-error">{{ errors.code }}</span>
        </label>
        <label>
          Nama department
          <input v-model="editing.name" maxlength="100" required />
          <span v-if="errors.name" class="field-error">{{ errors.name }}</span>
        </label>
        <label>
          <span>Batas ukuran upload (MB) <span class="muted">— kosongkan untuk ikut batas global</span></span>
          <input v-model="editing.max_upload_mb" type="number" min="1" />
          <span v-if="errors.max_upload_mb" class="field-error">{{ errors.max_upload_mb }}</span>
        </label>
      </form>
      <template #footer>
        <button class="btn" @click="editing = null">Batal</button>
        <button class="btn primary" form="dept-form" :disabled="busy">Simpan</button>
      </template>
    </Modal>
  </div>
</template>
