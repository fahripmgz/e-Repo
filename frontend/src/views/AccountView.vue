<script setup>
import { ref } from 'vue'
import { api } from '../api.js'
import { session } from '../store.js'
import { ROLES } from '../utils.js'
import { toast } from '../toast.js'

const current = ref('')
const next = ref('')
const confirmPw = ref('')
const errors = ref({})
const busy = ref(false)

async function submit() {
  errors.value = {}
  if (next.value !== confirmPw.value) {
    errors.value = { confirm: 'Konfirmasi password tidak sama.' }
    return
  }
  busy.value = true
  try {
    await api('/auth/password', { method: 'PUT', body: { current_password: current.value, new_password: next.value } })
    toast('Password berhasil diubah.')
    current.value = next.value = confirmPw.value = ''
  } catch (e) {
    errors.value = Object.keys(e.errors || {}).length ? e.errors : { general: e.message }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="page narrow">
    <header class="page-head"><h1>Akun Saya</h1></header>

    <div class="card">
      <dl class="meta-grid">
        <dt>Nama</dt><dd>{{ session.user.name }}</dd>
        <dt>Username</dt><dd>{{ session.user.username }}</dd>
        <dt>Role</dt><dd>{{ ROLES[session.user.role] }}</dd>
        <dt>Department</dt><dd>{{ session.user.department.name }}</dd>
      </dl>
    </div>

    <form class="card form" @submit.prevent="submit">
      <h2>Ganti Password</h2>
      <div v-if="errors.general" class="alert error">{{ errors.general }}</div>
      <label>
        Password lama
        <input v-model="current" type="password" autocomplete="current-password" required />
        <span v-if="errors.current_password" class="field-error">{{ errors.current_password }}</span>
      </label>
      <label>
        <span>Password baru <span class="muted">(minimal 8 karakter)</span></span>
        <input v-model="next" type="password" autocomplete="new-password" minlength="8" required />
        <span v-if="errors.new_password" class="field-error">{{ errors.new_password }}</span>
      </label>
      <label>
        Ulangi password baru
        <input v-model="confirmPw" type="password" autocomplete="new-password" required />
        <span v-if="errors.confirm" class="field-error">{{ errors.confirm }}</span>
      </label>
      <div class="form-actions">
        <button class="btn primary" :disabled="busy">Simpan Password</button>
      </div>
    </form>
  </div>
</template>
