import { reactive } from 'vue'
import { api, setCsrfToken } from './api.js'

export const session = reactive({
  user: null,
  appName: 'Repository Dokumen',
  loaded: false,
})

let loading = null

export function loadSession(force = false) {
  if (session.loaded && !force) return Promise.resolve(session.user)
  if (!loading) {
    loading = api('/auth/me')
      .then((res) => {
        session.user = res.user
        session.appName = res.app_name || session.appName
        setCsrfToken(res.csrf_token)
        document.title = session.appName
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
}

export function hasRole(...roles) {
  return !!session.user && roles.includes(session.user.role)
}
