<script setup>
import { onMounted, ref } from 'vue'
import { api } from '../api.js'
import { formatBytes, formatDate } from '../utils.js'
import { toast, toastError } from '../toast.js'

const items = ref([])
const retention = ref(30)
const loading = ref(true)

async function load() {
  loading.value = true
  try {
    const res = await api('/trash')
    items.value = res.data
    retention.value = res.retention_days
  } catch (e) {
    toastError(e)
  } finally {
    loading.value = false
  }
}

function daysLeft(item) {
  const ms = new Date(item.expires_at.replace(' ', 'T')) - new Date()
  return Math.max(0, Math.ceil(ms / 86400000))
}

async function restore(item) {
  try {
    await api('/trash/restore', { method: 'POST', body: { type: item.type, id: item.id } })
    toast(`"${item.name}" dipulihkan ke lokasi asalnya.`)
    load()
  } catch (e) {
    toastError(e)
  }
}

async function purge(item) {
  const extra = item.type === 'folder' ? ` beserta ${item.documents_count} dokumen di dalamnya` : ''
  if (!confirm(`Hapus permanen "${item.name}"${extra}? Tindakan ini tidak bisa dibatalkan.`)) return
  try {
    await api('/trash/purge', { method: 'POST', body: { type: item.type, id: item.id } })
    toast(`"${item.name}" dihapus permanen.`)
    load()
  } catch (e) {
    toastError(e)
  }
}

async function emptyTrash() {
  if (!confirm(`Hapus permanen semua ${items.value.length} item di Sampah? Tindakan ini tidak bisa dibatalkan.`)) return
  try {
    const res = await api('/trash/empty', { method: 'POST' })
    toast(`${res.purged} item dihapus permanen.`)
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
        <h1>Sampah</h1>
        <p class="muted">
          Dokumen dan folder yang dihapus disimpan di sini selama {{ retention }} hari, lalu dihapus permanen otomatis.
        </p>
      </div>
      <button v-if="items.length" class="btn danger" @click="emptyTrash">Kosongkan sampah</button>
    </header>

    <div class="card table-wrap">
      <table>
        <thead>
          <tr>
            <th>Nama</th>
            <th>Lokasi asal</th>
            <th>Dihapus oleh</th>
            <th class="num">Ukuran</th>
            <th>Sisa waktu</th>
            <th class="actions">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="loading"><td colspan="6" class="empty">Memuat…</td></tr>
          <tr v-else-if="!items.length">
            <td colspan="6" class="empty">
              <div class="trash-empty">
                <strong>Sampah kosong</strong>
                <span>Dokumen yang Anda hapus akan muncul di sini dan masih bisa dipulihkan.</span>
              </div>
            </td>
          </tr>
          <tr v-for="item in items" :key="item.type + item.id">
            <td>
              <div class="name-cell">
                <span v-if="item.type === 'folder'" class="ico-folder"></span>
                <span v-else class="ext">{{ item.extension }}</span>
                <span>
                  <span class="item-name">{{ item.name }}</span>
                  <small v-if="item.type === 'folder'" class="muted block">{{ item.documents_count }} dokumen di dalamnya</small>
                </span>
              </div>
            </td>
            <td>{{ item.location }}</td>
            <td>
              {{ item.deleted_by || '-' }}
              <small class="muted block">{{ formatDate(item.deleted_at) }}</small>
            </td>
            <td class="num">{{ formatBytes(item.size_bytes) }}</td>
            <td>
              <span class="badge" :class="daysLeft(item) <= 3 ? 'off' : 'plain'">{{ daysLeft(item) }} hari</span>
            </td>
            <td class="actions">
              <button class="btn sm" @click="restore(item)">Pulihkan</button>
              <button class="btn sm danger" @click="purge(item)">Hapus permanen</button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
