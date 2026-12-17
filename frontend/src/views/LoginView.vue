<script setup>
import { onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { login, session } from '../store.js'
import Icon from '../components/Icon.vue'

const REMEMBER_KEY = 'erepo.username'

const route = useRoute()
const router = useRouter()
const username = ref('')
const password = ref('')
const remember = ref(false)
const showPassword = ref(false)
const capsLock = ref(false)
const error = ref(route.query.expired ? 'Sesi Anda telah berakhir. Silakan masuk kembali.' : '')
const busy = ref(false)
const passwordInput = ref(null)
const usernameInput = ref(null)

onMounted(() => {
  try {
    const saved = localStorage.getItem(REMEMBER_KEY)
    if (saved) {
      username.value = saved
      remember.value = true
      passwordInput.value?.focus()
      return
    }
  } catch {
    /* penyimpanan browser tidak tersedia */
  }
  usernameInput.value?.focus()
})

function checkCaps(e) {
  capsLock.value = !!e.getModifierState?.('CapsLock')
}

async function submit() {
  error.value = ''
  busy.value = true
  try {
    await login(username.value.trim(), password.value)
    try {
      if (remember.value) localStorage.setItem(REMEMBER_KEY, username.value.trim())
      else localStorage.removeItem(REMEMBER_KEY)
    } catch {
      /* abaikan */
    }
    const target = typeof route.query.redirect === 'string' && route.query.redirect.startsWith('/') ? route.query.redirect : '/dashboard'
    router.replace(target)
  } catch (e) {
    error.value = e.message
    password.value = ''
    passwordInput.value?.focus()
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="login-page">
    <section class="login-aside" aria-hidden="true">
      <div class="login-brand">
        <span v-if="session.logoUrl" class="login-logo-box"><img :src="session.logoUrl" alt="" /></span>
        <img v-else src="/favicon.svg" alt="" width="40" height="40" />
        <span class="brand-text">
          <strong>{{ session.appName }}</strong>
          <small v-if="session.companyName">{{ session.companyName }}</small>
        </span>
      </div>

      <!-- Ilustrasi: map department yang terbuka, dengan satu dokumen yang sedang dibagikan -->
      <div class="scene">
        <div class="folder f-back"><span class="tab">FIN</span></div>
        <div class="folder f-mid"><span class="tab">HRD</span></div>
        <div class="paper p1"><i></i><i></i><i class="short"></i></div>
        <div class="paper p2"><i></i><i class="short"></i><i></i></div>
        <div class="folder f-front"><span class="tab">IT</span></div>

        <div class="doc-card">
          <span class="ext">pdf</span>
          <span class="doc-card-text">
            <strong>SOP Rekrutmen 2027</strong>
            <small>Dibagikan ke Finance, bisa diunduh</small>
          </span>
        </div>
        <div class="lock-chip"><Icon name="lock" /> Tersimpan di server internal</div>
      </div>

      <div>
        <p class="login-claim">Satu lemari arsip untuk semua department.</p>
        <p class="login-sub">Simpan, cari, dan bagikan dokumen dengan hak akses yang jelas.</p>
      </div>
    </section>

    <section class="login-main">
      <form class="login-card" @submit.prevent="submit">
        <img class="login-logo" :src="session.logoUrl || '/favicon.svg'" alt="" height="44" />
        <h1>Selamat datang</h1>
        <p class="muted">
          {{ `Masuk ke ${session.appName}${session.companyName ? ' ' + session.companyName : ''} dengan akun yang diberikan administrator.` }}
        </p>

        <div v-if="error" class="alert error" role="alert">{{ error }}</div>

        <label>
          Username
          <input ref="usernameInput" v-model="username" autocomplete="username" autocapitalize="none" spellcheck="false" required />
        </label>

        <label>
          Password
          <span class="pw-field">
            <input
              ref="passwordInput"
              v-model="password"
              :type="showPassword ? 'text' : 'password'"
              autocomplete="current-password"
              required
              @keydown="checkCaps"
              @keyup="checkCaps"
            />
            <button
              type="button"
              class="pw-toggle"
              :aria-label="showPassword ? 'Sembunyikan password' : 'Tampilkan password'"
              :title="showPassword ? 'Sembunyikan password' : 'Tampilkan password'"
              @click="showPassword = !showPassword"
            >
              <Icon :name="showPassword ? 'eyeOff' : 'eye'" />
            </button>
          </span>
          <small v-if="capsLock" class="caps-warn">Caps Lock sedang aktif</small>
        </label>

        <label class="check">
          <input v-model="remember" type="checkbox" />
          Ingat username di komputer ini
        </label>

        <button class="btn primary block lg" :disabled="busy">{{ busy ? 'Memproses…' : 'Masuk' }}</button>

        <p class="login-help muted">Lupa password? Minta admin department Anda untuk mengatur ulang.</p>
      </form>
    </section>
  </div>
</template>
