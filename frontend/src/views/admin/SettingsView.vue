<script setup>
import { onMounted, ref } from 'vue'
import { api, apiForm } from '../../api.js'
import { session, applyBranding } from '../../store.js'
import { toast, toastError } from '../../toast.js'
import AntivirusPanel from '../../components/AntivirusPanel.vue'

const form = ref(null)
const types = ref([])
const hardLimit = ref(0)
const errors = ref({})
const busy = ref(false)
const mail = ref(null)
const branding = ref(null)
const uploading = ref('')

async function uploadImage(kind, e) {
  const file = e.target.files[0]
  e.target.value = ''
  if (!file) return
  const fd = new FormData()
  fd.append(kind, file)
  await sendBranding(kind, fd, kind === 'logo' ? 'Logo diperbarui.' : 'Ikon diperbarui.')
}

async function removeImage(kind) {
  const fd = new FormData()
  fd.append('remove_' + kind, '1')
  await sendBranding(kind, fd, kind === 'logo' ? 'Logo dikembalikan ke bawaan.' : 'Ikon dikembalikan ke bawaan.')
}

async function sendBranding(kind, fd, message) {
  uploading.value = kind
  try {
    const res = await apiForm('/settings/branding', fd)
    branding.value = res.data.branding
    applyBranding(res.data.branding)
    toast(message)
  } catch (e) {
    toastError(e.errors?.[kind] ? { message: e.errors[kind] } : e)
  } finally {
    uploading.value = ''
  }
}
const testing = ref(false)
const mailForm = ref(null)
const mailErrors = ref({})
const savingMail = ref(false)

const SMTP_PRESETS = [
  { label: 'Office 365', host: 'smtp.office365.com', port: 587, encryption: 'tls' },
  { label: 'Google Workspace', host: 'smtp.gmail.com', port: 587, encryption: 'tls' },
  { label: 'Zoho', host: 'smtp.zoho.com', port: 465, encryption: 'ssl' },
  { label: 'cPanel / hosting', host: 'mail.domainanda.co.id', port: 465, encryption: 'ssl' },
]

function applyPreset(p) {
  Object.assign(mailForm.value, { host: p.host, port: p.port, encryption: p.encryption })
}

async function saveMail() {
  savingMail.value = true
  mailErrors.value = {}
  try {
    const res = await api('/settings/mail', { method: 'PUT', body: mailForm.value })
    apply(res.data)
    toast('Pengaturan email disimpan.')
  } catch (e) {
    mailErrors.value = e.errors || {}
    toastError(e)
  } finally {
    savingMail.value = false
  }
}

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
    company_name: data.company_name,
    max_upload_mb: data.max_upload_mb,
    allowed_extensions: [...data.allowed_extensions],
    trash_retention_days: data.trash_retention_days,
    session_idle_minutes: data.session_idle_minutes,
    session_max_hours: data.session_max_hours,
  }
  mail.value = data.mail
  mailForm.value = { ...data.mail_config, password: '', clear_password: false }
  branding.value = data.branding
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
    applyBranding(res.data.branding)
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

    <section v-if="branding" class="card brand-card">
      <header class="panel-head">
        <h2>Logo &amp; ikon</h2>
        <span class="muted">PNG, JPG, WEBP, atau SVG. Maksimal 2 MB.</span>
      </header>
      <div class="brand-grid">
        <div class="brand-item">
          <div class="brand-preview wide">
            <img v-if="branding.logo_url" :src="branding.logo_url" alt="Logo saat ini" />
            <span v-else class="muted">Logo bawaan</span>
          </div>
          <div>
            <strong>Logo</strong>
            <p class="muted small">Tampil di menu samping dan halaman login. Disarankan latar transparan, tinggi minimal 80 px.</p>
            <div class="brand-actions">
              <label class="btn sm">
                {{ uploading === 'logo' ? 'Mengunggah…' : branding.logo_url ? 'Ganti logo' : 'Unggah logo' }}
                <input type="file" accept="image/png,image/jpeg,image/webp,image/svg+xml" hidden @change="uploadImage('logo', $event)" />
              </label>
              <button v-if="branding.logo_url" class="btn sm danger" @click="removeImage('logo')">Kembalikan bawaan</button>
            </div>
          </div>
        </div>
        <div class="brand-item">
          <div class="brand-preview square">
            <img :src="branding.icon_url || '/favicon.svg'" alt="Ikon saat ini" />
          </div>
          <div>
            <strong>Ikon tab browser</strong>
            <p class="muted small">Gambar persegi, misalnya 64 × 64 px. Tampil di tab browser dan bookmark.</p>
            <div class="brand-actions">
              <label class="btn sm">
                {{ uploading === 'icon' ? 'Mengunggah…' : branding.icon_url ? 'Ganti ikon' : 'Unggah ikon' }}
                <input type="file" accept="image/png,image/jpeg,image/webp,image/svg+xml" hidden @change="uploadImage('icon', $event)" />
              </label>
              <button v-if="branding.icon_url" class="btn sm danger" @click="removeImage('icon')">Kembalikan bawaan</button>
            </div>
          </div>
        </div>
      </div>
    </section>

    <form v-if="form" class="card form" @submit.prevent="save">
      <label>
        Nama aplikasi
        <input v-model="form.app_name" maxlength="100" required />
        <span v-if="errors.app_name" class="field-error">{{ errors.app_name }}</span>
      </label>

      <label>
        Nama perusahaan
        <input v-model="form.company_name" maxlength="100" required />
        <small class="muted">Tampil di bawah nama aplikasi, di halaman login, dan di menu samping.</small>
        <span v-if="errors.company_name" class="field-error">{{ errors.company_name }}</span>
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

      <fieldset>
        <legend>Keamanan sesi login</legend>
        <div class="grid-2">
          <label>
            Keluar otomatis bila tidak aktif (menit)
            <input v-model.number="form.session_idle_minutes" type="number" min="5" max="1440" required />
            <small class="muted">Peringatan muncul 1 menit sebelumnya. Bawaan 120 menit.</small>
            <span v-if="errors.session_idle_minutes" class="field-error">{{ errors.session_idle_minutes }}</span>
          </label>
          <label>
            Batas maksimal sesi sejak login (jam)
            <input v-model.number="form.session_max_hours" type="number" min="1" max="72" required />
            <small class="muted">Wajib login ulang setelah ini walaupun tetap aktif. Bawaan 12 jam.</small>
            <span v-if="errors.session_max_hours" class="field-error">{{ errors.session_max_hours }}</span>
          </label>
        </div>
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

    <section v-if="mail && mailForm" class="card mail-card">
      <header class="panel-head">
        <h2>Email</h2>
        <span class="badge" :class="mail.enabled ? 'ok' : 'off'">{{ mail.enabled ? 'Aktif' : 'Belum diatur' }}</span>
      </header>

      <form class="form" @submit.prevent="saveMail">
        <div class="mode-switch" role="radiogroup" aria-label="Sumber pengaturan email">
          <label class="vis-option" :class="{ active: mailForm.mode === 'custom' }">
            <input v-model="mailForm.mode" type="radio" value="custom" />
            <span>
              <strong>Atur di sini</strong>
              <small>Isi server SMTP perusahaan (Office 365, Google Workspace, atau mail server sendiri).</small>
            </span>
          </label>
          <label class="vis-option" :class="{ active: mailForm.mode === 'env' }">
            <input v-model="mailForm.mode" type="radio" value="env" />
            <span>
              <strong>Ikuti file .env server</strong>
              <small>{{ mailForm.env_configured ? 'Saat ini memakai pengaturan MAIL_* di .env.' : 'Belum ada pengaturan MAIL_* di .env.' }}</small>
            </span>
          </label>
        </div>

        <template v-if="mailForm.mode === 'custom'">
          <div class="smtp-presets">
            <span class="muted small">Isi cepat:</span>
            <button v-for="p in SMTP_PRESETS" :key="p.label" type="button" class="chip-btn" @click="applyPreset(p)">{{ p.label }}</button>
          </div>
          <div class="grid-3">
            <label class="span-2">
              Host SMTP
              <input v-model.trim="mailForm.host" placeholder="smtp.office365.com" autocomplete="off" />
              <span v-if="mailErrors.host" class="field-error">{{ mailErrors.host }}</span>
            </label>
            <label>
              Port
              <input v-model.number="mailForm.port" type="number" min="1" max="65535" />
              <span v-if="mailErrors.port" class="field-error">{{ mailErrors.port }}</span>
            </label>
          </div>
          <label>
            Enkripsi
            <select v-model="mailForm.encryption">
              <option value="tls">STARTTLS (biasanya port 587)</option>
              <option value="ssl">SSL/TLS (biasanya port 465)</option>
              <option value="none">Tanpa enkripsi (hanya jaringan internal)</option>
            </select>
          </label>
          <div class="grid-2">
            <label>
              Username
              <input v-model.trim="mailForm.username" autocomplete="off" placeholder="arsip@perusahaan.co.id" />
            </label>
            <label>
              Password
              <input
                v-model="mailForm.password"
                type="password"
                autocomplete="new-password"
                :placeholder="mailForm.has_password ? 'Tersimpan. Kosongkan bila tidak diubah' : 'Password atau app password'"
              />
              <small v-if="mailForm.has_password" class="muted">
                Password tersimpan terenkripsi.
                <button type="button" class="link danger-link" @click="mailForm.clear_password = true; mailForm.has_password = false">Hapus password</button>
              </small>
            </label>
          </div>
          <div class="grid-2">
            <label>
              Alamat pengirim
              <input v-model.trim="mailForm.from_address" type="email" placeholder="no-reply@perusahaan.co.id" />
              <span v-if="mailErrors.from_address" class="field-error">{{ mailErrors.from_address }}</span>
            </label>
            <label>
              Nama pengirim
              <input v-model="mailForm.from_name" maxlength="100" :placeholder="session.appName" />
            </label>
          </div>
          <div class="grid-2">
            <label>
              <span>Domain penerima yang diizinkan <span class="muted">(opsional)</span></span>
              <input v-model="mailForm.allowed_domains" placeholder="perusahaan.co.id, mitra.co.id" />
              <small class="muted">Kosong = boleh mengirim dokumen ke semua domain.</small>
            </label>
            <label>
              Batas ukuran lampiran (MB)
              <input v-model.number="mailForm.max_attachment_mb" type="number" min="1" max="50" />
              <span v-if="mailErrors.max_attachment_mb" class="field-error">{{ mailErrors.max_attachment_mb }}</span>
            </label>
          </div>
          <label class="check">
            <input v-model="mailForm.verify_peer" type="checkbox" />
            Periksa sertifikat SSL server email (matikan hanya untuk mail server internal bersertifikat sendiri)
          </label>
        </template>

        <label>
          Alamat aplikasi
          <input v-model.trim="mailForm.app_url" placeholder="https://repo.perusahaan.co.id" />
          <small class="muted">Dipakai untuk tombol "Buka dokumen" di email.</small>
          <span v-if="mailErrors.app_url" class="field-error">{{ mailErrors.app_url }}</span>
        </label>

        <div class="form-actions">
          <button type="button" class="btn" :disabled="testing || !mail.enabled" @click="testEmail">
            {{ testing ? 'Mengirim…' : 'Kirim email uji ke saya' }}
          </button>
          <button class="btn primary" :disabled="savingMail">{{ savingMail ? 'Menyimpan…' : 'Simpan pengaturan email' }}</button>
        </div>
        <p class="muted small">Simpan dulu, lalu kirim email uji. Email uji dikirim ke alamat email akun Anda.</p>
      </form>
    </section>

    <AntivirusPanel />
  </div>
</template>
