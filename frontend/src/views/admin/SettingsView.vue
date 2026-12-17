<script setup>
import { onMounted, ref } from 'vue'
import { api } from '../../api.js'
import { session } from '../../store.js'
import { toast, toastError } from '../../toast.js'

const form = ref(null)
const types = ref([])
const hardLimit = ref(0)
const errors = ref({})
const busy = ref(false)
const mail = ref(null)
const testing = ref(false)

async function testEmail() {
  testing.value = true
  try {
    toast((await api('/settings/test-email', { method: 'POST' })).message)
  } catch (e) {
    toastError(e.errors?.email ? { message: e.errors.email } : e)
  } finally {
    testing.value = false
  }
}

function apply(data) {
  form.value = {
    app_name: data.app_name,
    max_upload_mb: data.max_upload_mb,
    allowed_extensions: [...data.allowed_extensions],
    trash_retention_days: data.trash_retention_days,
  }
  mail.value = data.mail
  types.value = data.supported_types
  hardLimit.value = data.hard_limit_mb
}

onMounted(async () => {
  try {
    apply((await api('/settings')).data)
  } catch (e) {
    toastError(e)
  }
})

async function save() {
  busy.value = true
  errors.value = {}
  try {
    const res = await api('/settings', { method: 'PUT', body: form.value })
    apply(res.data)
    session.appName = res.data.app_name
    document.title = res.data.app_name
    toast('Pengaturan disimpan.')
  } catch (e) {
    errors.value = e.errors || {}
    toastError(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="page narrow">
    <header class="page-head">
      <div>
        <h1>Pengaturan Sistem</h1>
        <p class="muted">Hanya Super Admin yang dapat mengubah pengaturan ini.</p>
      </div>
    </header>

    <form v-if="form" class="card form" @submit.prevent="save">
      <label>
        Nama aplikasi
        <input v-model="form.app_name" maxlength="100" required />
        <span v-if="errors.app_name" class="field-error">{{ errors.app_name }}</span>
      </label>

      <label>
        Batas ukuran upload global (MB)
        <input v-model.number="form.max_upload_mb" type="number" min="1" :max="hardLimit" required />
        <small class="muted">
          Berlaku untuk semua department yang tidak punya batas khusus. Maksimal {{ hardLimit }} MB
          (batas server, diatur lewat UPLOAD_HARD_LIMIT_MB di file .env).
        </small>
        <span v-if="errors.max_upload_mb" class="field-error">{{ errors.max_upload_mb }}</span>
      </label>

      <fieldset>
        <legend>Tipe file yang diizinkan</legend>
        <div class="type-grid">
          <label v-for="t in types" :key="t.extension" class="check">
            <input v-model="form.allowed_extensions" type="checkbox" :value="t.extension" />
            <span><strong>.{{ t.extension }}</strong> <small class="muted">{{ t.label }}</small></span>
          </label>
        </div>
        <span v-if="errors.allowed_extensions" class="field-error">{{ errors.allowed_extensions }}</span>
      </fieldset>

      <label>
        Masa simpan Sampah (hari)
        <input v-model.number="form.trash_retention_days" type="number" min="1" max="365" required />
        <small class="muted">Dokumen di Sampah dihapus permanen otomatis setelah lewat dari jumlah hari ini.</small>
        <span v-if="errors.trash_retention_days" class="field-error">{{ errors.trash_retention_days }}</span>
      </label>

      <div class="form-actions">
        <button class="btn primary" :disabled="busy">Simpan pengaturan</button>
      </div>
    </form>

    <section v-if="mail" class="card mail-card">
      <header class="panel-head">
        <h2>Email</h2>
        <span class="badge" :class="mail.enabled ? 'ok' : 'off'">{{ mail.enabled ? 'Aktif' : 'Belum diatur' }}</span>
      </header>
      <dl v-if="mail.enabled" class="meta-grid">
        <dt>Server SMTP</dt><dd>{{ mail.host }}:{{ mail.port }} ({{ mail.encryption }})</dd>
        <dt>Pengirim</dt><dd>{{ mail.from_name }} &lt;{{ mail.from }}&gt;</dd>
        <dt>Batas lampiran</dt><dd>{{ mail.max_attachment_mb }} MB</dd>
        <dt>Domain penerima</dt><dd>{{ mail.allowed_domains.length ? mail.allowed_domains.join(', ') : 'Semua domain' }}</dd>
      </dl>
      <p v-else class="muted">
        Isi pengaturan MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD dan MAIL_FROM_ADDRESS di file .env server,
        lalu jalankan ulang container. Sampai itu diisi, notifikasi berbagi dan kirim dokumen lewat email tidak aktif.
      </p>
      <p class="muted small">Pengaturan server email ada di file .env agar password SMTP tidak tersimpan di database.</p>
      <div v-if="mail.enabled" class="form-actions">
        <button class="btn" :disabled="testing" @click="testEmail">{{ testing ? 'Mengirim…' : 'Kirim email uji ke saya' }}</button>
      </div>
    </section>
  </div>
</template>
