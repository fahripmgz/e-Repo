<script setup>
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { session, logout, hasRole } from './store.js'
import { ROLES } from './utils.js'
import ToastHost from './components/ToastHost.vue'
import SessionWarning from './components/SessionWarning.vue'
import Icon from './components/Icon.vue'
import NotificationBell from './components/NotificationBell.vue'
import { notifications } from './notifications.js'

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
  <SessionWarning />
  <router-view v-if="bare" />

  <div v-else-if="session.user" class="shell">
    <aside class="sidebar">
      <div class="brand" :class="{ 'has-logo': session.logoUrl }">
        <img v-if="session.logoUrl" :src="session.logoUrl" alt="" class="brand-logo" />
        <img v-else src="/favicon.svg" alt="" width="34" height="34" />
        <span class="brand-text">
          <strong>{{ session.appName }}</strong>
          <small v-if="session.companyName">{{ session.companyName }}</small>
        </span>
        <NotificationBell />
      </div>

      <nav>
        <router-link to="/dashboard" class="nav-item"><Icon name="dashboard" /> Dashboard</router-link>
        <router-link to="/explorer" class="nav-item"><Icon name="folder" /> Folder dokumen</router-link>
        <router-link to="/documents" class="nav-item"><Icon name="search" /> Cari dokumen</router-link>
        <router-link to="/upload" class="nav-item"><Icon name="upload" /> Upload</router-link>
        <router-link to="/inbox" class="nav-item">
          <Icon name="inbox" /> Inbox
          <span v-if="notifications.requests" class="nav-count warm" :title="`${notifications.requests} permintaan dokumen menunggu`">{{ notifications.requests > 99 ? '99+' : notifications.requests }}</span>
          <span v-if="notifications.unread" class="nav-count" :title="`${notifications.unread} notifikasi belum dibaca`">{{ notifications.unread > 99 ? '99+' : notifications.unread }}</span>
        </router-link>
        <router-link to="/trash" class="nav-item"><Icon name="trash" /> Sampah</router-link>

        <template v-if="hasRole('super_admin', 'dept_admin')">
          <p class="nav-label">Administrasi</p>
          <router-link to="/admin/users" class="nav-item"><Icon name="users" /> User</router-link>
          <router-link v-if="hasRole('super_admin')" to="/admin/departments" class="nav-item">
            <Icon name="building" /> Department
          </router-link>
          <router-link v-if="hasRole('super_admin')" to="/admin/settings" class="nav-item">
            <Icon name="settings" /> Pengaturan
          </router-link>
        </template>
      </nav>

      <div class="me">
        <router-link to="/account" class="me-link" title="Akun saya">
          <span class="avatar">{{ initials }}</span>
          <span class="me-info">
            <strong>{{ session.user.name }}</strong>
            <small>{{ ROLES[session.user.role] }}, {{ session.user.department.code }}</small>
          </span>
        </router-link>
        <button class="icon-btn" title="Keluar" aria-label="Keluar" @click="doLogout"><Icon name="logout" /></button>
      </div>
    </aside>

    <main class="content">
      <router-view />
    </main>
  </div>
</template>
