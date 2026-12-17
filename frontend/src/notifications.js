import { reactive } from 'vue'
import { api } from './api.js'

// Jumlah notifikasi belum dibaca, diperbarui berkala (dan saat tab kembali aktif).
export const notifications = reactive({ unread: 0 })

const POLL_MS = 45000
let timer = null

export async function refreshUnread() {
  try {
    notifications.unread = (await api('/notifications/unread-count', { passive: true })).unread
  } catch {
    /* abaikan; dicoba lagi pada putaran berikutnya */
  }
}

function onVisible() {
  if (document.visibilityState === 'visible') refreshUnread()
}

export function startNotifications() {
  stopNotifications()
  refreshUnread()
  timer = setInterval(() => document.visibilityState === 'visible' && refreshUnread(), POLL_MS)
  document.addEventListener('visibilitychange', onVisible)
}

export function stopNotifications() {
  if (timer) clearInterval(timer)
  timer = null
  notifications.unread = 0
  document.removeEventListener('visibilitychange', onVisible)
}

export function setUnread(n) {
  notifications.unread = n
}
