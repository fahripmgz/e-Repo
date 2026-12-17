<script setup>
import { computed, onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api.js'
import { notifications, setUnread } from '../notifications.js'
import { formatDate, timeAgo } from '../utils.js'
import { toastError } from '../toast.js'
import RequestModal from '../components/RequestModal.vue'
import RequestsPanel from '../components/RequestsPanel.vue'
import { watch } from 'vue'

const router = useRouter()
const route = useRoute()
const TABS = ['notifications', 'incoming', 'outgoing']
const tab = ref(TABS.includes(route.query.tab) ? route.query.tab : 'notifications')
const asking = ref(false)
const panel = ref(null)

watch(() => route.query.tab, (t) => {
  tab.value = TABS.includes(t) ? t : 'notifications'
  if (tab.value === 'notifications') load()
})

function setTab(t) {
  router.replace({ query: t === 'notifications' ? {} : { tab: t } })
}

function requestSent() {
  if (tab.value === 'outgoing') panel.value?.load()
  else setTab('outgoing')
}
const filter = ref('all')
const items = ref([])
const total = ref(0)
const page = ref(1)
const perPage = 20
const loading = ref(false)
const totalPages = computed(() => Math.max(1, Math.ceil(total.value / perPage)))

const TYPE_LABEL = {
  share: 'Dibagikan',
  email: 'Email',
  trash: 'Sampah',
  restore: 'Dipulihkan',
  request: 'Permintaan',
  request_done: 'Dipenuhi',
  request_rejected: 'Ditolak',
}

async function load() {
  loading.value = true
  try {
    const res = await api('/notifications', {
      query: { filter: filter.value === 'unread' ? 'unread' : undefined, page: page.value, per_page: perPage },
    })
    items.value = res.data
    total.value = res.total
    setUnread(res.unread)
  } catch (e) {
    toastError(e)
  } finally {
    loading.value = false
  }
}

function setFilter(f) {
  filter.value = f
  page.value = 1
  load()
}

async function markRead(n) {
  const res = await api('/notifications/read', { method: 'POST', body: { ids: [n.id] } })
  n.read = true
  setUnread(res.unread)
}

async function open(n) {
  if (!n.read) await markRead(n)
  if (n.link) router.push(n.link)
}

async function readAll() {
  const res = await api('/notifications/read', { method: 'POST', body: { all: true } })
  setUnread(res.unread)
  load()
}

async function remove(n) {
  const res = await api(`/notifications/${n.id}`, { method: 'DELETE' })
  setUnread(res.unread)
  load()
}

async function clearRead() {
  if (!confirm('Hapus semua notifikasi yang sudah dibaca?')) return
  const res = await api('/notifications/clear-read', { method: 'POST' })
  setUnread(res.unread)
  load()
}

onMounted(() => tab.value === 'notifications' && load())
</script>

<template>
  <div class="page narrow">
    <header class="page-head">
      <div>
        <h1>Inbox</h1>
        <p class="muted">Pemberitahuan dan permintaan dokumen dari user atau department lain.</p>
      </div>
      <div class="head-actions">
        <template v-if="tab === 'notifications'">
          <button class="btn" :disabled="!notifications.unread" @click="readAll">Tandai semua dibaca</button>
          <button class="btn" @click="clearRead">Hapus yang sudah dibaca</button>
        </template>
        <button class="btn primary" @click="asking = true"><Icon name="plus" /> Minta dokumen</button>
      </div>
    </header>

    <nav class="inbox-tabs" aria-label="Bagian inbox">
      <button :class="{ active: tab === 'notifications' }" @click="setTab('notifications')">
        Notifikasi <span v-if="notifications.unread" class="tab-count">{{ notifications.unread }}</span>
      </button>
      <button :class="{ active: tab === 'incoming' }" @click="setTab('incoming')">
        Permintaan masuk <span v-if="notifications.requests" class="tab-count warm">{{ notifications.requests }}</span>
      </button>
      <button :class="{ active: tab === 'outgoing' }" @click="setTab('outgoing')">Permintaan saya</button>
    </nav>

    <RequestsPanel v-if="tab !== 'notifications'" ref="panel" :box="tab" />
    <template v-else>
    <div class="tabs">
      <button :class="{ active: filter === 'all' }" @click="setFilter('all')">Semua</button>
      <button :class="{ active: filter === 'unread' }" @click="setFilter('unread')">
        Belum dibaca<template v-if="notifications.unread"> ({{ notifications.unread }})</template>
      </button>
    </div>

    <div class="card inbox">
      <p v-if="loading && !items.length" class="empty">Memuat…</p>
      <div v-else-if="!items.length" class="empty">
        {{ filter === 'unread' ? 'Semua notifikasi sudah dibaca.' : 'Inbox kosong. Notifikasi baru akan muncul di sini.' }}
      </div>
      <ul v-else class="inbox-list">
        <li v-for="n in items" :key="n.id" :class="{ unread: !n.read }">
          <span class="dot" aria-hidden="true"></span>
          <button class="inbox-main" @click="open(n)">
            <span class="inbox-top">
              <span class="badge plain">{{ TYPE_LABEL[n.type] || 'Info' }}</span>
              <small class="muted" :title="formatDate(n.created_at)">{{ timeAgo(n.created_at) }}</small>
            </span>
            <strong>{{ n.title }}</strong>
            <span v-if="n.body" class="inbox-body">{{ n.body }}</span>
          </button>
          <span class="inbox-actions">
            <button v-if="!n.read" class="btn sm" @click="markRead(n)">Tandai dibaca</button>
            <button class="icon-btn" title="Hapus notifikasi" aria-label="Hapus notifikasi" @click="remove(n)">✕</button>
          </span>
        </li>
      </ul>
    </div>

    <div v-if="totalPages > 1" class="pager">
      <button class="btn sm" :disabled="page <= 1" @click="page--; load()">‹ Sebelumnya</button>
      <span>Halaman {{ page }} dari {{ totalPages }}</span>
      <button class="btn sm" :disabled="page >= totalPages" @click="page++; load()">Berikutnya ›</button>
    </div>
    </template>

    <RequestModal v-if="asking" @close="asking = false" @sent="requestSent" />
  </div>
</template>
