<script>
// Cache daftar department/user agar tidak diambil ulang setiap kali komponen dibuka.
let directoryCache = null
</script>

<script setup>
// Pengaturan siapa yang boleh melihat/mengunduh dokumen.
// v-model: { visibility, allow_download, shares: [{ type, id, permission }] }
import { computed, onMounted, ref } from 'vue'
import { api } from '../api.js'
import { session } from '../store.js'
import { VISIBILITY } from '../utils.js'

const model = defineModel({ type: Object, required: true })
defineProps({ error: String })

const directory = ref({ departments: [], users: [] })
const targetType = ref('department')
const targetId = ref('')
const targetPermission = ref('view')

onMounted(async () => {
  directoryCache ??= api('/directory').catch((e) => {
    directoryCache = null
    throw e
  })
  try {
    directory.value = await directoryCache
  } catch {
    /* daftar gagal dimuat; dropdown berbagi akan kosong */
  }
})

const options = computed(() => {
  const taken = new Set(model.value.shares.map((s) => `${s.type}:${s.id}`))
  const list =
    targetType.value === 'department'
      ? directory.value.departments.map((d) => ({ id: d.id, label: `${d.name} (${d.code})` }))
      : directory.value.users
          .filter((u) => u.id !== session.user?.id)
          .map((u) => ({ id: u.id, label: `${u.name} — ${u.department_name}` }))
  return list.filter((o) => !taken.has(`${targetType.value}:${o.id}`))
})

function nameOf(share) {
  if (share.name) return share.name
  const list = share.type === 'department' ? directory.value.departments : directory.value.users
  return list.find((x) => x.id === share.id)?.name || `#${share.id}`
}

function addShare() {
  if (!targetId.value) return
  model.value.shares.push({ type: targetType.value, id: Number(targetId.value), permission: targetPermission.value })
  targetId.value = ''
}

function removeShare(i) {
  model.value.shares.splice(i, 1)
}
</script>

<template>
  <fieldset class="access">
    <legend>Siapa yang boleh mengakses?</legend>

    <div class="vis-options">
      <label v-for="(info, key) in VISIBILITY" :key="key" class="vis-option" :class="{ active: model.visibility === key }">
        <input v-model="model.visibility" type="radio" name="visibility" :value="key" />
        <span>
          <strong>{{ info.label }}</strong>
          <small>{{ info.hint }}</small>
        </span>
      </label>
    </div>

    <label v-if="model.visibility === 'department' || model.visibility === 'public'" class="check">
      <input v-model="model.allow_download" type="checkbox" />
      Izinkan pengguna lain mengunduh file (jika tidak dicentang, hanya bisa melihat)
    </label>

    <div v-if="model.visibility === 'shared'" class="share-box">
      <div class="share-add">
        <select v-model="targetType" @change="targetId = ''">
          <option value="department">Department</option>
          <option value="user">User</option>
        </select>
        <select v-model="targetId">
          <option value="">— pilih {{ targetType === 'department' ? 'department' : 'user' }} —</option>
          <option v-for="o in options" :key="o.id" :value="o.id">{{ o.label }}</option>
        </select>
        <select v-model="targetPermission">
          <option value="view">Hanya lihat</option>
          <option value="download">Lihat &amp; unduh</option>
        </select>
        <button type="button" class="btn" :disabled="!targetId" @click="addShare">Tambah</button>
      </div>

      <p v-if="!model.shares.length" class="muted">Belum ada department atau user yang dipilih.</p>
      <ul v-else class="share-list">
        <li v-for="(s, i) in model.shares" :key="s.type + s.id">
          <span class="badge plain">{{ s.type === 'department' ? 'Department' : 'User' }}</span>
          <span class="grow">{{ nameOf(s) }}</span>
          <select v-model="s.permission">
            <option value="view">Hanya lihat</option>
            <option value="download">Lihat &amp; unduh</option>
          </select>
          <button type="button" class="icon-btn" title="Hapus" @click="removeShare(i)">✕</button>
        </li>
      </ul>

      <div class="notify-box">
        <label class="check">
          <input v-model="model.notify" type="checkbox" />
          Kirim email pemberitahuan ke penerima baru
        </label>
        <textarea
          v-if="model.notify"
          v-model="model.note"
          rows="2"
          maxlength="1000"
          placeholder="Pesan untuk penerima (opsional)"
        ></textarea>
        <small class="muted">Email dikirim ke user yang punya alamat email. Penerima lama tidak dikirimi ulang.</small>
      </div>
    </div>

    <p v-if="error" class="field-error">{{ error }}</p>
  </fieldset>
</template>
