<script setup>
// Pengaturan & pemantauan antivirus (ClamAV) untuk super admin.
import { onMounted, ref } from 'vue'
import { api } from '../api.js'
import { formatDate, timeAgo } from '../utils.js'
import { toast, toastError } from '../toast.js'
import PromptModal from './PromptModal.vue'

const av = ref(null)
const form = ref(null)
const errors = ref({})
const saving = ref(false)
const testing = ref(false)
const testResult = ref(null)
const releasing = ref(null)

const EVENT = {
  upload_blocked: { label: 'Upload diblokir', cls: 'st-rejected' },
  quarantined: { label: 'Dikarantina', cls: 'st-rejected' },
  released: { label: 'Karantina dilepas', cls: 'st-open' },
}

function fill(data) {
  av.value = data
  form.value = { enabled: data.enabled, on_error: data.on_error, rescan_days: data.rescan_days }
}

async function load() {
  try {
    fill((await api('/admin/antivirus')).data)
  } catch (e) {
    toastError(e)
  }
}

async function save() {
  errors.value = {}
  saving.value = true
  try {
    fill((await api('/admin/antivirus', { method: 'PUT', body: form.value })).data)
    toast('Pengaturan antivirus disimpan.')
  } catch (e) {
    errors.value = e.errors || {}
    if (!e.errors) toastError(e)
  } finally {
    saving.value = false
  }
}

async function runTest() {
  testing.value = true
  testResult.value = null
  try {
    testResult.value = await api('/admin/antivirus/test', { method: 'POST' })
  } catch (e) {
    testResult.value = { ok: false, message: e.message }
  } finally {
    testing.value = false
  }
}

async function rescanAll() {
  if (!confirm('Jadwalkan scan ulang semua dokumen? Scan berjalan bertahap di latar belakang.')) return
  try {
    const res = await api('/admin/antivirus/rescan', { method: 'POST' })
    fill(res.data)
    toast(`${res.queued} dokumen dijadwalkan untuk scan ulang.`)
  } catch (e) {
    toastError(e)
  }
}

async function release(note) {
  const doc = releasing.value
  releasing.value = null
  try {
    fill((await api(`/admin/antivirus/documents/${doc.id}/release`, { method: 'POST', body: { note } })).data)
    toast(`Karantina "${doc.title}" dilepas.`)
  } catch (e) {
    toastError(e)
  }
}

onMounted(async () => {
  await load()
  if (location.hash === '#antivirus') {
    requestAnimationFrame(() => document.getElementById('antivirus')?.scrollIntoView({ behavior: 'smooth', block: 'start' }))
  }
})
</script>

<template>
  <section v-if="av && form" id="antivirus" class="card av-card">
    <header class="panel-head">
      <h2>Antivirus</h2>
      <span v-if="!av.installed" class="badge off">Belum dipasang</span>
      <span v-else-if="!av.enabled" class="badge off">Dimatikan</span>
      <span v-else-if="av.reachable" class="badge ok">Aktif</span>
      <span v-else class="badge warn">Tidak terhubung</span>
    </header>

    <p v-if="!av.installed" class="alert">
      ClamAV belum dipasang di server. Jalankan versi terbaru docker-compose.yml (service <code>clamav</code>), atau isi <code>CLAMAV_HOST</code> di file .env.
    </p>
    <p v-else-if="!av.reachable" class="alert error">
      Pemindai belum bisa dihubungi: {{ av.error }}
      <template v-if="form.on_error === 'reject'"> Selama itu, upload ditunda.</template>
      Saat container baru pertama kali jalan, ClamAV mengunduh database virus selama beberapa menit.
    </p>

    <div class="av-stats">
      <div><span class="av-num">{{ av.counts.clean }}</span><small>Bersih</small></div>
      <div><span class="av-num" :class="{ danger: av.counts.infected }">{{ av.counts.infected }}</span><small>Dikarantina</small></div>
      <div><span class="av-num">{{ av.due }}</span><small>Menunggu scan</small></div>
      <div class="av-ver">
        <small>Mesin & database virus</small>
        <span>{{ av.version || '-' }}</span>
        <small class="muted">Scan ulang terakhir: {{ av.last_run ? timeAgo(av.last_run) : 'belum pernah' }}</small>
      </div>
    </div>

    <form class="form" @submit.prevent="save">
      <label class="check">
        <input v-model="form.enabled" type="checkbox" :disabled="!av.installed" />
        Scan setiap dokumen yang diupload
      </label>

      <div class="field">
        <span class="field-label">Saat pemindai tidak tersedia</span>
        <div class="mode-switch" role="radiogroup" aria-label="Saat pemindai tidak tersedia">
          <label class="vis-option" :class="{ active: form.on_error === 'reject' }">
            <input v-model="form.on_error" type="radio" value="reject" />
            <span>
              <strong>Tunda upload</strong>
              <small>Lebih aman. User diminta mencoba lagi beberapa menit kemudian.</small>
            </span>
          </label>
          <label class="vis-option" :class="{ active: form.on_error === 'accept' }">
            <input v-model="form.on_error" type="radio" value="accept" />
            <span>
              <strong>Terima, scan nanti</strong>
              <small>Upload tetap jalan; dokumen discan begitu pemindai kembali.</small>
            </span>
          </label>
        </div>
      </div>

      <label class="av-days">
        Scan ulang dokumen bersih setiap
        <span class="inline-input"><input v-model.number="form.rescan_days" type="number" min="1" max="90" /> hari</span>
        <small class="muted">Database virus diperbarui setiap hari, jadi scan ulang bisa menangkap virus yang belum dikenali saat dokumen diupload.</small>
        <span v-if="errors.rescan_days" class="field-error">{{ errors.rescan_days }}</span>
      </label>

      <div class="form-actions">
        <button type="button" class="btn" :disabled="testing || !av.installed" @click="runTest">{{ testing ? 'Menguji…' : 'Uji pemindai' }}</button>
        <button type="button" class="btn" :disabled="!av.active" @click="rescanAll">Scan ulang semua sekarang</button>
        <button class="btn primary" :disabled="saving">{{ saving ? 'Menyimpan…' : 'Simpan pengaturan antivirus' }}</button>
      </div>
      <p v-if="testResult" class="alert" :class="testResult.ok ? 'ok' : 'error'">{{ testResult.message }}</p>
      <p class="muted small">Uji pemindai memakai file uji EICAR, file contoh standar yang aman dan dikenali semua antivirus.</p>
    </form>

    <template v-if="av.quarantined.length">
      <h3 class="av-sub">Dokumen dikarantina</h3>
      <p class="muted small">Tidak bisa dibuka, diunduh, disalin, atau dikirim. Hapus dokumennya, atau lepas karantina bila sudah dipastikan aman (false positive).</p>
      <ul class="av-list">
        <li v-for="d in av.quarantined" :key="d.id">
          <span class="grow">
            <router-link :to="`/documents/${d.id}`"><strong>{{ d.title }}</strong></router-link>
            <span v-if="d.in_trash" class="badge plain">Di Sampah</span>
            <small class="muted block">{{ d.signature }}. Pemilik {{ d.owner }}, {{ d.department }}. Terdeteksi {{ formatDate(d.scanned_at) }}</small>
          </span>
          <button class="btn sm" @click="releasing = d">Lepas karantina</button>
        </li>
      </ul>
    </template>

    <h3 class="av-sub">Riwayat</h3>
    <p v-if="!av.events.length" class="muted small">Belum ada file yang diblokir atau dikarantina.</p>
    <ul v-else class="av-list">
      <li v-for="e in av.events" :key="e.id">
        <span class="req-status" :class="EVENT[e.kind].cls">{{ EVENT[e.kind].label }}</span>
        <span class="grow">
          <strong>{{ e.file_name }}</strong>
          <small class="muted block">{{ e.signature }}<template v-if="e.user">. Oleh {{ e.user }}</template></small>
        </span>
        <small class="muted" :title="formatDate(e.created_at)">{{ timeAgo(e.created_at) }}</small>
      </li>
    </ul>

    <PromptModal
      v-if="releasing"
      title="Lepas karantina"
      label="Alasan (tercatat di riwayat)"
      confirm-text="Lepas karantina"
      :maxlength="150"
      @close="releasing = null"
      @submit="release"
    />
  </section>
</template>
