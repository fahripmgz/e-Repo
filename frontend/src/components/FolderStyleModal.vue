<script setup>
import { ref } from 'vue'
import { api } from '../api.js'
import { toastError } from '../toast.js'
import { FOLDER_COLORS } from '../utils.js'
import Modal from './Modal.vue'

const props = defineProps({ folder: { type: Object, required: true } })
const emit = defineEmits(['close', 'saved'])

const color = ref(props.folder.color || 'manila')
const label = ref(props.folder.label || '')
const busy = ref(false)
const SUGGESTIONS = ['Penting', 'Rahasia', 'Arsip', 'Proses', 'Final']

async function save() {
  busy.value = true
  try {
    await api(`/folders/${props.folder.id}`, { method: 'PUT', body: { color: color.value, label: label.value } })
    emit('saved')
  } catch (e) {
    toastError(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Modal :title="`Warna & label: ${folder.name}`" @close="emit('close')">
    <form id="folder-style" class="form" @submit.prevent="save">
      <fieldset class="plain-fieldset">
        <legend>Warna folder</legend>
        <div class="swatches" role="radiogroup" aria-label="Warna folder">
          <label v-for="(c, key) in FOLDER_COLORS" :key="key" class="swatch" :class="{ active: color === key }" :title="c.label">
            <input v-model="color" type="radio" name="color" :value="key" />
            <span class="ico-folder big-ish" :style="{ background: c.hex }"></span>
            <small>{{ c.label }}</small>
          </label>
        </div>
      </fieldset>

      <label>
        <span>Label <span class="muted">(opsional, maks. 30 karakter)</span></span>
        <input v-model="label" maxlength="30" placeholder="Contoh: Penting" />
      </label>
      <div class="label-suggest">
        <button v-for="s in SUGGESTIONS" :key="s" type="button" class="chip-btn" @click="label = s">{{ s }}</button>
        <button v-if="label" type="button" class="chip-btn ghost" @click="label = ''">Hapus label</button>
      </div>

      <div class="style-preview">
        <span class="ico-folder" :style="{ background: FOLDER_COLORS[color].hex }"></span>
        <strong>{{ folder.name }}</strong>
        <span v-if="label" class="folder-label" :style="{ '--c': FOLDER_COLORS[color].hex }">{{ label }}</span>
      </div>
    </form>
    <template #footer>
      <button class="btn" @click="emit('close')">Batal</button>
      <button class="btn primary" form="folder-style" :disabled="busy">Simpan</button>
    </template>
  </Modal>
</template>
