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
    const target = typeof route.query.redirect === 'string' && route.query.redirect.startsWith('/') ? route.query.redirect : '/dashboard'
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
    <section class="login-aside" aria-hidden="true">
      <div class="login-brand">
        <img src="/favicon.svg" alt="" width="40" height="40" />
        <span>{{ session.appName }}</span>
      </div>
      <div class="login-stack">
        <div class="sheet s3"><span>FIN</span></div>
        <div class="sheet s2"><span>HRD</span></div>
        <div class="sheet s1"><span>IT</span></div>
      </div>
      <p class="login-claim">Dokumen setiap department, tersimpan di server perusahaan dan mudah ditemukan.</p>
    </section>

    <section class="login-main">
      <form class="login-card" @submit.prevent="submit">
        <h1>Masuk</h1>
        <p class="muted">Gunakan akun yang diberikan administrator.</p>

        <div v-if="error" class="alert error">{{ error }}</div>

        <label>
          Username
          <input v-model="username" autocomplete="username" required autofocus />
        </label>
        <label>
          Password
          <input v-model="password" type="password" autocomplete="current-password" required />
        </label>
        <button class="btn primary block lg" :disabled="busy">{{ busy ? 'Memproses…' : 'Masuk' }}</button>
      </form>
    </section>
  </div>
</template>
