<script setup>
import { onBeforeUnmount, ref } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../api.js'
import { notifications, setUnread } from '../notifications.js'
import { timeAgo } from '../utils.js'
import Icon from './Icon.vue'

const router = useRouter()
const open = ref(false)
const items = ref([])
const loading = ref(false)
const root = ref(null)

async function toggle() {
  open.value = !open.value
  if (!open.value) return
  loading.value = true
  try {
    const res = await api('/notifications', { query: { per_page: 8 } })
    items.value = res.data
    setUnread(res.unread)
  } finally {
    loading.value = false
  }
}

async function openItem(n) {
  open.value = false
  if (!n.read) {
    const res = await api('/notifications/read', { method: 'POST', body: { ids: [n.id] } })
    setUnread(res.unread)
  }
  router.push(n.link || '/inbox')
}

async function readAll() {
  const res = await api('/notifications/read', { method: 'POST', body: { all: true } })
  setUnread(res.unread)
  items.value = items.value.map((i) => ({ ...i, read: true }))
}

function onDoc(e) {
  if (open.value && root.value && !root.value.contains(e.target)) open.value = false
}
document.addEventListener('mousedown', onDoc)
onBeforeUnmount(() => document.removeEventListener('mousedown', onDoc))
</script>

<template>
  <div ref="root" class="bell">
    <button
      class="icon-btn bell-btn"
      :aria-label="`Notifikasi, ${notifications.unread} belum dibaca`"
      title="Notifikasi"
      @click="toggle"
    >
      <Icon name="bell" />
      <span v-if="notifications.unread" class="bell-count">{{ notifications.unread > 99 ? '99+' : notifications.unread }}</span>
    </button>

    <div v-if="open" class="bell-panel" role="dialog" aria-label="Notifikasi">
      <header>
        <strong>Notifikasi</strong>
        <button v-if="notifications.unread" class="link small-link" @click="readAll">Tandai semua dibaca</button>
      </header>
      <p v-if="loading && !items.length" class="muted bell-empty">Memuat…</p>
      <p v-else-if="!items.length" class="muted bell-empty">Belum ada notifikasi.</p>
      <ul v-else>
        <li v-for="n in items" :key="n.id" :class="{ unread: !n.read }" @click="openItem(n)">
          <span class="dot" aria-hidden="true"></span>
          <span class="bell-text">
            <strong>{{ n.title }}</strong>
            <small class="muted">{{ timeAgo(n.created_at) }}</small>
          </span>
        </li>
      </ul>
      <footer><router-link to="/inbox" @click="open = false">Buka Inbox</router-link></footer>
    </div>
  </div>
</template>
