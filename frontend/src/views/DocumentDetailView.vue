<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api.js'
import { formatBytes, formatDate } from '../utils.js'
import { toast, toastError } from '../toast.js'
import AccessEditor from '../components/AccessEditor.vue'
import VisibilityBadge from '../components/VisibilityBadge.vue'
import SendEmailModal from '../components/SendEmailModal.vue'

const route = useRoute()
const router = useRouter()
const doc = ref(null)
const notFound = ref('')
const form = ref(null)
const errors = ref({})
const saving = ref(false)
const emailing = ref(false)

const locationLink = computed(() => ({
  name: 'explorer',
  query: {
    space: doc.value.space,
    dept: doc.value.space === 'department' ? doc.value.department.id : undefined,
    folder: doc.value.folder?.id,
  },
}))

function fillForm(d) {
  form.value = {
    title: d.title,
    description: d.description || '',
    access: {
      visibility: d.visibility,
      allow_download: d.allow_download,
      shares: (d.shares || []).map((s) => ({ ...s })),
      notify: true,
      note: '',
    },
  }
}

onMounted(async () => {
  try {
    doc.value = (await api(`/documents/${route.params.id}`)).data
    if (doc.value.permissions.manage) fillForm(doc.value)
  } catch (e) {
    notFound.value = e.message
  }
})

async function save() {
  errors.value = {}
  saving.value = true
  try {
    const res = await api(`/documents/${doc.value.id}`, {
      method: 'PUT',
      body: {
        title: form.value.title,
        description: form.value.description,
        visibility: form.value.access.visibility,
        allow_download: form.value.access.allow_download,
        shares: form.value.access.shares.map(({ type, id, permission }) => ({ type, id, permission })),
        notify: form.value.access.notify,
        note: form.value.access.note,
      },
    })
    doc.value = res.data
    fillForm(res.data)
    toast('Perubahan disimpan.')
  } catch (e) {
    errors.value = e.errors || {}
    toastError(e)
  } finally {
    saving.value = false
  }
}

async function remove() {
  if (!confirm(`Pindahkan "${doc.value.title}" ke Sampah? Dokumen masih bisa dipulihkan dari menu Sampah.`)) return
  try {
    await api(`/documents/${doc.value.id}`, { method: 'DELETE' })
    toast('Dokumen dipindahkan ke Sampah.')
    router.push(locationLink.value)
  } catch (e) {
    toastError(e)
  }
}
</script>

<template>
  <div class="page narrow">
    <a class="back" href="#" @click.prevent="router.back()">‹ Kembali</a>

    <div v-if="notFound" class="card empty">{{ notFound }}</div>

    <template v-else-if="doc">
      <header class="page-head">
        <div>
          <h1>{{ doc.title }}</h1>
          <p class="muted">{{ doc.original_name }}</p>
        </div>
        <div class="head-actions">
          <a v-if="doc.previewable" :href="`/api/documents/${doc.id}/preview`" target="_blank" rel="noopener" class="btn">Lihat</a>
          <button v-if="doc.permissions.download" class="btn" @click="emailing = true">Kirim email</button>
          <a v-if="doc.permissions.download" :href="`/api/documents/${doc.id}/download`" class="btn primary">Unduh</a>
        </div>
      </header>

      <div class="card">
        <dl class="meta-grid">
          <dt>Akses</dt>
          <dd>
            <VisibilityBadge :value="doc.visibility" />
            <span v-if="!doc.permissions.download" class="muted"> · Anda hanya dapat melihat</span>
          </dd>
          <dt>Lokasi</dt>
          <dd>
            <router-link :to="locationLink">
              {{ doc.space === 'personal' ? 'Folder Saya (' + doc.owner.name + ')' : doc.department.name }}<template v-if="doc.folder"> / {{ doc.folder.name }}</template>
            </router-link>
          </dd>
          <dt>Pemilik</dt>
          <dd>{{ doc.owner.name }} — {{ doc.department.name }}</dd>
          <dt>Ukuran</dt>
          <dd>{{ formatBytes(doc.size_bytes) }}</dd>
          <dt>Diunggah</dt>
          <dd>{{ formatDate(doc.created_at) }}</dd>
          <dt>Diubah</dt>
          <dd>{{ formatDate(doc.updated_at) }}</dd>
          <dt>SHA-256</dt>
          <dd><code class="hash">{{ doc.sha256 }}</code></dd>
          <template v-if="doc.description">
            <dt>Deskripsi</dt>
            <dd class="pre">{{ doc.description }}</dd>
          </template>
        </dl>
      </div>

      <form v-if="form" class="card form" @submit.prevent="save">
        <h2>Ubah informasi &amp; hak akses</h2>
        <label>
          Judul dokumen
          <input v-model="form.title" maxlength="200" required />
          <span v-if="errors.title" class="field-error">{{ errors.title }}</span>
        </label>
        <label>
          Deskripsi
          <textarea v-model="form.description" rows="3" maxlength="2000"></textarea>
        </label>
        <AccessEditor v-model="form.access" :error="errors.shares || errors.visibility" />
        <div class="form-actions">
          <button type="button" class="btn danger" @click="remove">Pindahkan ke Sampah</button>
          <span class="grow"></span>
          <button class="btn primary" :disabled="saving">{{ saving ? 'Menyimpan…' : 'Simpan Perubahan' }}</button>
        </div>
      </form>
    </template>
    <SendEmailModal v-if="emailing && doc" :doc="doc" @close="emailing = false" />
  </div>
</template>
