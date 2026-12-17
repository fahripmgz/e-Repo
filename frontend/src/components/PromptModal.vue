<script setup>
import { nextTick, onMounted, ref } from 'vue'
import Modal from './Modal.vue'

const props = defineProps({
  title: { type: String, required: true },
  label: { type: String, default: 'Nama' },
  initial: { type: String, default: '' },
  confirmText: { type: String, default: 'Simpan' },
  maxlength: { type: Number, default: 150 },
})
const emit = defineEmits(['submit', 'close'])

const value = ref(props.initial)
const input = ref(null)

onMounted(async () => {
  await nextTick()
  input.value?.focus()
  // Pilih nama tanpa ekstensi, seperti di Finder / Explorer.
  const dot = props.initial.lastIndexOf('.')
  input.value?.setSelectionRange(0, dot > 0 ? dot : props.initial.length)
})

function submit() {
  const v = value.value.trim()
  if (v) emit('submit', v)
}
</script>

<template>
  <Modal :title="title" @close="emit('close')">
    <form id="prompt-form" class="form" @submit.prevent="submit">
      <label>
        {{ label }}
        <input ref="input" v-model="value" :maxlength="maxlength" required />
      </label>
    </form>
    <template #footer>
      <button class="btn" @click="emit('close')">Batal</button>
      <button class="btn primary" form="prompt-form">{{ confirmText }}</button>
    </template>
  </Modal>
</template>
