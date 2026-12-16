<script setup>
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { login, session } from '../store.js'

const route = useRoute()
const router = useRouter()
const username = ref('')
const password = ref('')
const error = ref(route.query.expired ? 'Sesi Anda telah berakhir. Silakan login kembali.' : '')
const busy = ref(false)

async function submit() {
  error.value = ''
  busy.value = true
  try {
    await login(username.value.trim(), password.value)
    const target = typeof route.query.redirect === 'string' && route.query.redirect.startsWith('/') ? route.query.redirect : '/documents'
    router.replace(target)
  } catch (e) {
    error.value = e.message
    password.value = ''
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="login-page">
    <form class="login-card" @submit.prevent="submit">
      <img src="/favicon.svg" alt="" width="48" height="48" />
      <h1>{{ session.appName }}</h1>
      <p class="muted">Masuk dengan akun yang diberikan administrator.</p>

      <div v-if="error" class="alert error">{{ error }}</div>

      <label>
        Username
        <input v-model="username" autocomplete="username" required autofocus />
      </label>
      <label>
        Password
        <input v-model="password" type="password" autocomplete="current-password" required />
      </label>
      <button class="btn primary block" :disabled="busy">{{ busy ? 'Memproses…' : 'Masuk' }}</button>
    </form>
  </div>
</template>
