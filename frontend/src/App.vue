<script setup>
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { session, logout, hasRole } from './store.js'
import { ROLES } from './utils.js'
import ToastHost from './components/ToastHost.vue'

const route = useRoute()
const router = useRouter()

const bare = computed(() => !!route.meta.public)
const initials = computed(() =>
  (session.user?.name || '?')
    .split(' ')
    .map((p) => p[0])
    .slice(0, 2)
    .join('')
    .toUpperCase()
)

async function doLogout() {
  await logout()
  router.push({ name: 'login' })
}
</script>

<template>
  <ToastHost />
  <router-view v-if="bare" />

  <div v-else-if="session.user" class="shell">
    <aside class="sidebar">
      <div class="brand">
        <img src="/favicon.svg" alt="" width="30" height="30" />
        <span>{{ session.appName }}</span>
      </div>

      <nav>
        <p class="nav-label">Dokumen</p>
        <router-link to="/explorer" class="nav-item">
          <span class="ico">▣</span> Folder Dokumen
        </router-link>
        <router-link to="/documents" class="nav-item">
          <span class="ico">▤</span> Semua &amp; Pencarian
        </router-link>
        <router-link to="/upload" class="nav-item">
          <span class="ico">⤒</span> Upload Dokumen
        </router-link>

        <template v-if="hasRole('super_admin', 'dept_admin')">
          <p class="nav-label">Administrasi</p>
          <router-link to="/admin/users" class="nav-item"><span class="ico">☺</span> User</router-link>
          <router-link v-if="hasRole('super_admin')" to="/admin/departments" class="nav-item">
            <span class="ico">▦</span> Department
          </router-link>
          <router-link v-if="hasRole('super_admin')" to="/admin/settings" class="nav-item">
            <span class="ico">⚙</span> Pengaturan
          </router-link>
        </template>
      </nav>

      <div class="me">
        <div class="avatar">{{ initials }}</div>
        <div class="me-info">
          <strong>{{ session.user.name }}</strong>
          <small>{{ ROLES[session.user.role] }} · {{ session.user.department.code }}</small>
        </div>
        <div class="me-actions">
          <router-link to="/account" title="Akun saya">Akun</router-link>
          <button class="link" @click="doLogout">Keluar</button>
        </div>
      </div>
    </aside>

    <main class="content">
      <router-view />
    </main>
  </div>
</template>
