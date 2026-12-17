<script>
let directoryCache = null
</script>

<script setup>
// Kirim dokumen sebagai lampiran email.
import { computed, onMounted, ref } from 'vue'
import { api } from '../api.js'
import { formatBytes } from '../utils.js'
import { toast } from '../toast.js'
import Modal from './Modal.vue'

const props = defineProps({ doc: { type: Object, required: true } })
const emit = defineEmits(['close'])

const emails = ref([])
const draft = ref('')
const message = ref('')
const error = ref('')
const busy = ref(false)
const people = ref([])

onMounted(async () => {
  directoryCache ??= api('/directory').catch((e) => {
    directoryCache = null
    throw e
  })
  try {
    people.value = (await directoryCache).users.filter((u) => u.email)
  } catch {
    /* daftar kontak opsional */
  }
})

const suggestions = computed(() => {
  const q = draft.value.trim().toLowerCase()
  if (q.length < 2) return []
  return people.value
    .filter((u) => !emails.value.includes(u.email.toLowerCase()))
    .filter((u) => u.name.toLowerCase().includes(q) || u.email.toLowerCase().includes(q))
    .slice(0, 5)
})

function add(value = draft.value) {
  const parts = value.split(/[\s,;]+/).map((v) => v.trim().toLowerCase()).filter(Boolean)
  for (const p of parts) {
    if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(p)) {
      error.value = `"${p}" bukan alamat email yang valid.`
      return
    }
    if (!emails.value.includes(p)) emails.value.push(p)
  }
  draft.value = ''
  error.value = ''
}

function onKey(e) {
  if (['Enter', ',', ';', 'Tab'].includes(e.key) && draft.value.trim()) {
    e.preventDefault()
    add()
  } else if (e.key === 'Backspace' && !draft.value && emails.value.length) {
    emails.value.pop()
  }
}

async function send() {
  if (draft.value.trim()) add()
  if (error.value) return
  if (!emails.value.length) {
    error.value = 'Isi minimal satu alamat email.'
    return
  }
  busy.value = true
  try {
    const res = await api(`/documents/${props.doc.id}/email`, {
      method: 'POST',
      body: { emails: emails.value, message: message.value },
    })
    toast(res.message)
    emit('close')
  } catch (e) {
    error.value = e.errors?.emails || e.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Modal title="Kirim lewat email" @close="emit('close')">
    <form id="send-email-form" class="form" @submit.prevent="send">
      <div class="attach-line">
        <span class="ext">{{ doc.extension }}</span>
        <span class="grow">
          <strong>{{ doc.title }}</strong>
          <small class="muted block">{{ doc.original_name }}, {{ formatBytes(doc.size_bytes) }}, dikirim sebagai lampiran</small>
        </span>
      </div>

      <label>
        Penerima
        <div class="chips-input" @click="$refs.input.focus()">
          <span v-for="(m, i) in emails" :key="m" class="chip">
            {{ m }}
            <button type="button" aria-label="Hapus penerima" @click.stop="emails.splice(i, 1)">✕</button>
          </span>
          <input
            ref="input"
            v-model="draft"
            type="text"
            :placeholder="emails.length ? '' : 'Ketik nama atau alamat email, lalu Enter'"
            @keydown="onKey"
            @blur="draft.trim() && add()"
          />
        </div>
        <ul v-if="suggestions.length" class="suggest">
          <li v-for="u in suggestions" :key="u.id" @mousedown.prevent="add(u.email)">
            <strong>{{ u.name }}</strong> <span class="muted">{{ u.email }}, {{ u.department_name }}</span>
          </li>
        </ul>
      </label>

      <label>
        <span>Pesan <span class="muted">(opsional)</span></span>
        <textarea v-model="message" rows="3" maxlength="1000" placeholder="Contoh: Mohon direview sebelum rapat Jumat."></textarea>
      </label>

      <div v-if="error" class="alert error">{{ error }}</div>
    </form>
    <template #footer>
      <button class="btn" @click="emit('close')">Batal</button>
      <button class="btn primary" form="send-email-form" :disabled="busy">{{ busy ? 'Mengirim…' : 'Kirim email' }}</button>
    </template>
  </Modal>
</template>
