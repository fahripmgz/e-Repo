import { reactive } from 'vue'

// Clipboard aplikasi (Salin / Potong / Tempel). Bertahan selama tab browser terbuka.
export const clipboard = reactive({
  mode: null, // 'copy' | 'cut'
  items: [], // [{ type: 'folder'|'document', id, name }]
})

export function setClipboard(mode, items) {
  clipboard.mode = mode
  clipboard.items = items.map(({ type, id, name }) => ({ type, id, name }))
}

export function clearClipboard() {
  clipboard.mode = null
  clipboard.items = []
}
