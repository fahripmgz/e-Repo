<script setup>
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { sessionTimer, keepAlive } from '../sessionTimer.js'
import { logout } from '../store.js'

const router = useRouter()
const busy = ref(false)

const fmt = (s) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`

async function stay() {
  busy.value = true
  try {
    await keepAlive()
  } finally {
    busy.value = false
  }
}

async function leave() {
  await logout()
  router.push({ name: 'login' })
}
</script>

<template>
  <div v-if="sessionTimer.warning" class="modal-backdrop session-warning">
    <div class="modal" role="alertdialog" aria-modal="true" aria-labelledby="sw-title" aria-describedby="sw-desc">
      <div class="modal-body sw-body">
        <div class="sw-clock" aria-hidden="true">{{ fmt(sessionTimer.secondsLeft) }}</div>
        <h3 id="sw-title">
          {{ sessionTimer.reason === 'absolute' ? 'Sesi Anda segera berakhir' : 'Masih di sana?' }}
        </h3>
        <p id="sw-desc" class="muted">
          <template v-if="sessionTimer.reason === 'absolute'">
            Demi keamanan, setiap sesi berakhir setelah batas waktu maksimal sejak login.
            Simpan pekerjaan Anda, lalu masuk kembali.
          </template>
          <template v-else>
            Anda tidak aktif cukup lama. Demi keamanan, Anda akan dikeluarkan otomatis
            dalam {{ sessionTimer.secondsLeft }} detik.
          </template>
        </p>
      </div>
      <footer>
        <button class="btn" @click="leave">Keluar sekarang</button>
        <button v-if="sessionTimer.reason !== 'absolute'" class="btn primary" :disabled="busy" autofocus @click="stay">
          Tetap masuk
        </button>
      </footer>
    </div>
  </div>
</template>
