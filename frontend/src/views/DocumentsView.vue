<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api.js'
import { hasRole } from '../store.js'
import { formatBytes, formatDate } from '../utils.js'
import { toast, toastError } from '../toast.js'
import VisibilityBadge from '../components/VisibilityBadge.vue'

const route = useRoute()
const router = useRouter()

const tabs = computed(() => [
  { key: 'accessible', label: hasRole('super_admin') ? 'Semua Dokumen' : 'Semua yang Bisa Diakses' },
  { key: 'mine', label: 'Dokumen Saya' },
  { key: 'department', label: 'Department Saya' },
  { key: 'shared', label: 'Dibagikan ke Saya' },
  { key: 'public', label: 'Publik' },
])

const scope = ref(route.query.scope || 'accessible')
const q = ref(route.query.q || '')
const page = ref(Number(route.query.page) || 1)
const rows = ref([])
const meta = ref({ total: 0, page: 1, per_page: 20 })
const loading = ref(false)

const totalPages = computed(() => Math.max(1, Math.ceil(meta.value.total / meta.value.per_page)))

async function load() {
  loading.value = true
  try {
    const res = await api('/documents', { query: { scope: scope.value, q: q.value, page: page.value } })
    rows.value = res.data
    meta.value = res.meta
  } catch (e) {
    toastError(e)
  } finally {
    loading.value = false
  }
  router.replace({ query: { scope: scope.value, q: q.value || undefined, page: page.value > 1 ? page.value : undefined } })
}

let timer = null
watch(q, () => {
  clearTimeout(timer)
  timer = setTimeout(() => {
    page.value = 1
    load()
  }, 350)
})

function switchTab(key) {
  scope.value = key
  page.value = 1
  load()
}

function go(p) {
  page.value = p
  load()
}

async function remove(doc) {
  if (!confirm(`Pindahkan "${doc.title}" ke Sampah? Dokumen masih bisa dipulihkan dari menu Sampah.`)) return
  try {
    await api(`/documents/${doc.id}`, { method: 'DELETE' })
    toast('Dokumen dipindahkan ke Sampah.')
    load()
  } catch (e) {
    toastError(e)
  }
}

onMounted(load)
</script>

<template>
  <div class="page">
    <header class="page-head">
      <div>
        <h1>Dokumen</h1>
        <p class="muted">Dokumen tersimpan aman di server. Anda hanya melihat dokumen yang boleh Anda akses.</p>
      </div>
      <router-link to="/upload" class="btn primary">+ Upload Dokumen</router-link>
    </header>

    <div class="tabs">
      <button v-for="t in tabs" :key="t.key" :class="{ active: scope === t.key }" @click="switchTab(t.key)">
        {{ t.label }}
      </button>
    </div>

    <div class="toolbar">
      <input v-model="q" type="search" placeholder="Cari judul, nama file, atau deskripsi…" class="search" />
      <span class="muted">{{ meta.total }} dokumen</span>
    </div>

    <div class="card table-wrap">
      <table>
        <thead>
          <tr>
            <th>Judul</th>
            <th>Pemilik</th>
            <th>Akses</th>
            <th class="num">Ukuran</th>
            <th>Diunggah</th>
            <th class="actions">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="loading && !rows.length"><td colspan="6" class="empty">Memuat…</td></tr>
          <tr v-else-if="!rows.length"><td colspan="6" class="empty">Belum ada dokumen di sini.</td></tr>
          <tr v-for="d in rows" :key="d.id">
            <td>
              <router-link :to="`/documents/${d.id}`" class="doc-title">
                <span class="ext">{{ d.extension }}</span>
                {{ d.title }}
              </router-link>
              <small class="muted block">{{ d.original_name }}</small>
            </td>
            <td>
              {{ d.owner.name }}
              <small class="muted block">{{ d.department.name }}</small>
            </td>
            <td>
              <VisibilityBadge :value="d.visibility" />
                  <span v-if="d.scan?.status === 'infected'" class="badge quarantine">Karantina</span>
              <small v-if="!d.permissions.download" class="muted block">Hanya lihat</small>
            </td>
            <td class="num">{{ formatBytes(d.size_bytes) }}</td>
            <td>{{ formatDate(d.created_at) }}</td>
            <td class="actions">
              <a v-if="d.previewable" :href="`/api/documents/${d.id}/preview`" target="_blank" rel="noopener" class="btn sm">Lihat</a>
              <a v-if="d.permissions.download" :href="`/api/documents/${d.id}/download`" class="btn sm">Unduh</a>
              <router-link v-if="d.permissions.manage" :to="`/documents/${d.id}`" class="btn sm">Ubah</router-link>
              <button v-if="d.permissions.manage" class="btn sm danger" @click="remove(d)">Hapus</button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <div v-if="totalPages > 1" class="pager">
      <button class="btn sm" :disabled="page <= 1" @click="go(page - 1)">‹ Sebelumnya</button>
      <span>Halaman {{ page }} dari {{ totalPages }}</span>
      <button class="btn sm" :disabled="page >= totalPages" @click="go(page + 1)">Berikutnya ›</button>
    </div>
  </div>
</template>
