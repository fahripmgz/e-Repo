<script setup>
import { onMounted, ref, watch } from 'vue'
import { api } from '../../api.js'
import { session, hasRole } from '../../store.js'
import { ROLES, formatDate } from '../../utils.js'
import { toast, toastError } from '../../toast.js'
import Modal from '../../components/Modal.vue'

const rows = ref([])
const departments = ref([])
const q = ref('')
const deptFilter = ref('')
const editing = ref(null)
const errors = ref({})
const busy = ref(false)
const isSuper = hasRole('super_admin')

async function load() {
  try {
    rows.value = (await api('/users', { query: { q: q.value, department_id: deptFilter.value } })).data
  } catch (e) {
    toastError(e)
  }
}

let timer = null
watch([q, deptFilter], () => {
  clearTimeout(timer)
  timer = setTimeout(load, 300)
})

function open(u = null) {
  errors.value = {}
  editing.value = u
    ? {
        id: u.id,
        username: u.username,
        name: u.name,
        email: u.email || '',
        password: '',
        role: u.role,
        department_id: u.department.id,
        is_active: u.is_active,
      }
    : {
        id: null,
        username: '',
        name: '',
        email: '',
        password: '',
        role: 'user',
        department_id: isSuper ? '' : session.user.department.id,
        is_active: true,
      }
}

async function save() {
  busy.value = true
  errors.value = {}
  const { id, ...body } = editing.value
  try {
    await api(id ? `/users/${id}` : '/users', { method: id ? 'PUT' : 'POST', body })
    toast(id ? 'User diperbarui.' : 'User ditambahkan.')
    editing.value = null
    load()
  } catch (e) {
    errors.value = e.errors || {}
    if (!Object.keys(errors.value).length) toastError(e)
  } finally {
    busy.value = false
  }
}

async function remove(u) {
  if (!confirm(`Hapus user "${u.name}"?`)) return
  try {
    await api(`/users/${u.id}`, { method: 'DELETE' })
    toast('User dihapus.')
    load()
  } catch (e) {
    toastError(e)
  }
}

onMounted(async () => {
  load()
  if (isSuper) departments.value = (await api('/departments')).data
})
</script>

<template>
  <div class="page">
    <header class="page-head">
      <div>
        <h1>User</h1>
        <p class="muted" v-if="!isSuper">Anda mengelola user di department {{ session.user.department.name }}.</p>
      </div>
      <button class="btn primary" @click="open()">+ Tambah User</button>
    </header>

    <div class="toolbar">
      <input v-model="q" type="search" placeholder="Cari nama, username, email…" class="search" />
      <select v-if="isSuper" v-model="deptFilter">
        <option value="">Semua department</option>
        <option v-for="d in departments" :key="d.id" :value="d.id">{{ d.name }}</option>
      </select>
    </div>

    <div class="card table-wrap">
      <table>
        <thead>
          <tr>
            <th>Nama</th><th>Username</th><th>Department</th><th>Role</th>
            <th>Status</th><th>Login Terakhir</th><th class="actions">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="!rows.length"><td colspan="7" class="empty">Tidak ada user.</td></tr>
          <tr v-for="u in rows" :key="u.id">
            <td>{{ u.name }}<small v-if="u.email" class="muted block">{{ u.email }}</small></td>
            <td>{{ u.username }}</td>
            <td>{{ u.department.name }}</td>
            <td><span class="badge plain">{{ ROLES[u.role] }}</span></td>
            <td>
              <span class="badge" :class="u.is_active ? 'ok' : 'off'">{{ u.is_active ? 'Aktif' : 'Nonaktif' }}</span>
            </td>
            <td>{{ formatDate(u.last_login_at) }}</td>
            <td class="actions">
              <button class="btn sm" @click="open(u)">Ubah</button>
              <button v-if="u.id !== session.user.id" class="btn sm danger" @click="remove(u)">Hapus</button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <Modal v-if="editing" :title="editing.id ? 'Ubah User' : 'Tambah User'" @close="editing = null">
      <form id="user-form" class="form" @submit.prevent="save">
        <div class="grid-2">
          <label>
            Nama lengkap
            <input v-model="editing.name" maxlength="100" required />
            <span v-if="errors.name" class="field-error">{{ errors.name }}</span>
          </label>
          <label>
            Username
            <input v-model="editing.username" maxlength="50" required autocomplete="off" />
            <span v-if="errors.username" class="field-error">{{ errors.username }}</span>
          </label>
        </div>
        <label>
          <span>Email <span class="muted">(opsional)</span></span>
          <input v-model="editing.email" type="email" maxlength="150" />
          <span v-if="errors.email" class="field-error">{{ errors.email }}</span>
        </label>
        <label>
          {{ editing.id ? 'Reset password (kosongkan jika tidak diubah)' : 'Password awal' }}
          <input v-model="editing.password" type="password" autocomplete="new-password" :required="!editing.id" />
          <span v-if="errors.password" class="field-error">{{ errors.password }}</span>
        </label>
        <div v-if="isSuper" class="grid-2">
          <label>
            Department
            <select v-model="editing.department_id" required>
              <option value="" disabled>— pilih —</option>
              <option v-for="d in departments" :key="d.id" :value="d.id">{{ d.name }}</option>
            </select>
            <span v-if="errors.department_id" class="field-error">{{ errors.department_id }}</span>
          </label>
          <label>
            Role
            <select v-model="editing.role">
              <option v-for="(label, key) in ROLES" :key="key" :value="key">{{ label }}</option>
            </select>
          </label>
        </div>
        <label class="check">
          <input v-model="editing.is_active" type="checkbox" :disabled="editing.id === session.user.id" />
          Akun aktif (user nonaktif tidak bisa login)
        </label>
      </form>
      <template #footer>
        <button class="btn" @click="editing = null">Batal</button>
        <button class="btn primary" form="user-form" :disabled="busy">Simpan</button>
      </template>
    </Modal>
  </div>
</template>
