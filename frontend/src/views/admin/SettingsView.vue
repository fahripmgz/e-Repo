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

function apply(data) {
  form.value = {
    app_name: data.app_name,
    max_upload_mb: data.max_upload_mb,
    allowed_extensions: [...data.allowed_extensions],
  }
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

      <div class="form-actions">
        <button class="btn primary" :disabled="busy">Simpan Pengaturan</button>
      </div>
    </form>
  </div>
</template>
