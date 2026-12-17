import { reactive } from 'vue'
import { api } from './api.js'

/*
 * Penghitung sisa waktu sesi di browser.
 *  - Request otomatis (cek notifikasi, cek sesi) dikirim "pasif" dan tidak memperpanjang sesi.
 *  - Selama pengguna benar-benar memakai halaman (klik, ketik, gulir), sesi diperpanjang paling sering tiap 5 menit.
 *  - 1 menit sebelum habis muncul peringatan; bila tidak dijawab, pengguna dikeluarkan otomatis.
 */
export const sessionTimer = reactive({
  warning: false,
  secondsLeft: 0,
  reason: 'idle', // 'idle' | 'absolute'
})

const WARN_MS = 60 * 1000
const PING_EVERY_MS = 5 * 60 * 1000
const ACTIVITY_EVENTS = ['mousedown', 'keydown', 'touchstart', 'wheel']

let idleMs = 0
let maxAt = 0
let lastActive = 0
let lastPing = 0
let tick = null
let expiredHandler = () => {}
let pinging = false

export function setExpiredHandler(fn) {
  expiredHandler = fn
}

function apply(status) {
  if (!status) return
  const now = Date.now()
  idleMs = status.idle_seconds * 1000
  lastActive = now - (status.idle_seconds - status.idle_left) * 1000
  maxAt = now + status.absolute_left * 1000
}

function remaining() {
  return Math.min(lastActive + idleMs, maxAt) - Date.now()
}

/** Dipanggil setelah setiap request aktif yang berhasil (server ikut memperpanjang sesi). */
export function noteActivity() {
  if (!tick) return
  lastActive = Date.now()
  lastPing = lastActive
}

async function serverStatus() {
  const s = await api('/auth/session', { passive: true })
  apply(s)
  return s
}

async function check() {
  const r = remaining()
  if (r <= 0) {
    // Tanya server dulu: tab lain mungkin sudah memperpanjang sesi.
    try {
      const s = await serverStatus()
      if (s.expires_in > 0 && remaining() > 0) {
        sessionTimer.warning = remaining() <= WARN_MS
        return
      }
    } catch {
      /* 401 = sesi memang sudah habis */
    }
    expire()
    return
  }
  if (r <= WARN_MS) {
    if (!sessionTimer.warning) {
      try {
        await serverStatus()
      } catch {
        expire()
        return
      }
      if (remaining() > WARN_MS) return
      sessionTimer.reason = lastActive + idleMs <= maxAt ? 'idle' : 'absolute'
      sessionTimer.warning = true
    }
    sessionTimer.secondsLeft = Math.max(0, Math.ceil(remaining() / 1000))
  } else if (sessionTimer.warning) {
    sessionTimer.warning = false
  }
}

function onUserActivity() {
  // Saat peringatan tampil, pengguna harus memilih sendiri (Tetap masuk / Keluar).
  if (sessionTimer.warning || pinging) return
  if (Date.now() - lastPing < PING_EVERY_MS) return
  lastPing = Date.now()
  pinging = true
  api('/auth/keepalive', { method: 'POST' })
    .then(apply)
    .catch(() => {})
    .finally(() => (pinging = false))
}

export function startSessionTimer(status) {
  stopSessionTimer()
  apply(status)
  lastPing = Date.now()
  ACTIVITY_EVENTS.forEach((e) => window.addEventListener(e, onUserActivity, { passive: true }))
  tick = setInterval(check, 1000)
}

export function stopSessionTimer() {
  if (tick) clearInterval(tick)
  tick = null
  sessionTimer.warning = false
  ACTIVITY_EVENTS.forEach((e) => window.removeEventListener(e, onUserActivity))
}

/** Tombol "Tetap masuk". */
export async function keepAlive() {
  const s = await api('/auth/keepalive', { method: 'POST' })
  apply(s)
  lastPing = Date.now()
  sessionTimer.warning = false
}

function expire() {
  stopSessionTimer()
  expiredHandler()
}
