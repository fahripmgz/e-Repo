import { createRouter, createWebHistory } from 'vue-router'
import { session, loadSession, clearSession } from './store.js'
import { setUnauthorizedHandler, setActivityHandler } from './api.js'
import { setExpiredHandler, noteActivity } from './sessionTimer.js'

const routes = [
  { path: '/login', name: 'login', component: () => import('./views/LoginView.vue'), meta: { public: true } },
  { path: '/', redirect: '/dashboard' },
  { path: '/dashboard', name: 'dashboard', component: () => import('./views/DashboardView.vue') },
  { path: '/explorer', name: 'explorer', component: () => import('./views/ExplorerView.vue') },
  { path: '/documents', name: 'documents', component: () => import('./views/DocumentsView.vue') },
  { path: '/documents/:id(\\d+)', name: 'document', component: () => import('./views/DocumentDetailView.vue') },
  { path: '/upload', name: 'upload', component: () => import('./views/UploadView.vue') },
  { path: '/account', name: 'account', component: () => import('./views/AccountView.vue') },
  { path: '/trash', name: 'trash', component: () => import('./views/TrashView.vue') },
  { path: '/inbox', name: 'inbox', component: () => import('./views/InboxView.vue') },
  {
    path: '/admin/users',
    name: 'users',
    component: () => import('./views/admin/UsersView.vue'),
    meta: { roles: ['super_admin', 'dept_admin'] },
  },
  {
    path: '/admin/departments',
    name: 'departments',
    component: () => import('./views/admin/DepartmentsView.vue'),
    meta: { roles: ['super_admin'] },
  },
  {
    path: '/admin/settings',
    name: 'settings',
    component: () => import('./views/admin/SettingsView.vue'),
    meta: { roles: ['super_admin'] },
  },
  { path: '/:pathMatch(.*)*', redirect: '/dashboard' },
]

const router = createRouter({
  history: createWebHistory(),
  routes,
})

// Catatan: guard ini hanya untuk kenyamanan tampilan.
// Keamanan sebenarnya ada di API (setiap endpoint memeriksa login & role).
router.beforeEach(async (to) => {
  await loadSession()
  if (!to.meta.public && !session.user) {
    return { name: 'login', query: !['/', '/dashboard'].includes(to.fullPath) ? { redirect: to.fullPath } : {} }
  }
  if (to.name === 'login' && session.user) return { name: 'dashboard' }
  if (to.meta.roles && !to.meta.roles.includes(session.user.role)) return { name: 'dashboard' }
})

setActivityHandler(noteActivity)

// Sesi habis karena tidak aktif / batas maksimal: kembali ke login tanpa menunggu klik berikutnya.
setExpiredHandler(() => {
  if (!session.user) return
  clearSession()
  router.push({ name: 'login', query: { expired: '1' } })
})

setUnauthorizedHandler(() => {
  if (!session.user) return
  clearSession()
  router.push({ name: 'login', query: { expired: '1' } })
})

export default router
