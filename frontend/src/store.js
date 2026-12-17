import { reactive } from 'vue'
import { api, setCsrfToken } from './api.js'
import { startNotifications, stopNotifications } from './notifications.js'
import { startSessionTimer, stopSessionTimer } from './sessionTimer.js'

export const session = reactive({
  user: null,
  appName: 'Repository Dokumen',
  companyName: '',
  logoUrl: null,
  iconUrl: null,
  loaded: false,
})

let loading = null

/** Terapkan nama aplikasi, logo, dan ikon tab browser dari pengaturan super admin. */
export function applyBranding(b) {
  if (!b) return
  session.appName = b.app_name || session.appName
  session.companyName = b.company_name || ''
  session.logoUrl = b.logo_url || null
  session.iconUrl = b.icon_url || null
  document.title = session.appName
  let link = document.querySelector('link[rel="icon"]')
  if (!link) {
    link = document.createElement('link')
    link.rel = 'icon'
    document.head.appendChild(link)
  }
  link.removeAttribute('type')
  link.href = session.iconUrl || '/favicon.svg'
}

export function loadSession(force = false) {
  if (session.loaded && !force) return Promise.resolve(session.user)
  if (!loading) {
    loading = api('/auth/me')
      .then((res) => {
        session.user = res.user
        applyBranding(res.branding || { app_name: res.app_name })
        setCsrfToken(res.csrf_token)
        if (res.user) {
          startNotifications()
          return api('/auth/session', { passive: true }).then(startSessionTimer)
        }
      })
      .catch(() => {
        session.user = null
      })
      .finally(() => {
        session.loaded = true
        loading = null
      })
  }
  return loading.then(() => session.user)
}

export async function login(username, password) {
  const res = await api('/auth/login', { method: 'POST', body: { username, password } })
  session.user = res.user
  setCsrfToken(res.csrf_token)
  startNotifications()
  startSessionTimer(res.session)
  return res.user
}

export async function logout() {
  try {
    await api('/auth/logout', { method: 'POST' })
  } finally {
    clearSession()
  }
}

export function clearSession() {
  session.user = null
  setCsrfToken(null)
  stopNotifications()
  stopSessionTimer()
}

export function hasRole(...roles) {
  return !!session.user && roles.includes(session.user.role)
}
