<script setup>
// Explorer dokumen: pohon folder, copy/cut/paste, drag & drop, dan upload dengan menyeret file dari komputer.
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, uploadDocument } from '../api.js'
import { session, hasRole } from '../store.js'
import { clipboard, setClipboard, clearClipboard } from '../clipboard.js'
import { formatBytes, formatDate, folderHex } from '../utils.js'
import { toast, toastError } from '../toast.js'
import VisibilityBadge from '../components/VisibilityBadge.vue'
import ContextMenu from '../components/ContextMenu.vue'
import PromptModal from '../components/PromptModal.vue'
import SendEmailModal from '../components/SendEmailModal.vue'
import FolderStyleModal from '../components/FolderStyleModal.vue'

const DRAG_TYPE = 'application/x-erepo-items'
const isMac = /Mac|iPhone|iPad/.test(navigator.platform)
const mod = isMac ? '⌘' : 'Ctrl+'

const route = useRoute()
const router = useRouter()
const isSuper = hasRole('super_admin')

// ------------------------------------------------------------------ lokasi
const loc = computed(() => {
  const space = route.query.space === 'personal' ? 'personal' : 'department'
  return {
    space,
    dept: space === 'department' ? Number(route.query.dept) || session.user.department.id : null,
    folder: Number(route.query.folder) || null,
  }
})

function go(space, folder = null, dept = loc.value.dept) {
  router.push({
    name: 'explorer',
    query: {
      space,
      dept: space === 'department' && dept !== session.user.department.id ? dept : undefined,
      folder: folder || undefined,
    },
  })
}

function targetOf(space, folderId, dept = loc.value.dept) {
  return { space, department_id: space === 'department' ? dept : null, folder_id: folderId || null }
}
const currentTarget = computed(() => targetOf(loc.value.space, loc.value.folder))

// ------------------------------------------------------------------ data
const data = ref({ location: null, folders: [], documents: [], documents_total: 0 })
const loadingMore = ref(false)

async function loadMore() {
  loadingMore.value = true
  try {
    const res = await api('/explorer', {
      query: {
        space: loc.value.space,
        department_id: loc.value.dept,
        folder_id: loc.value.folder,
        offset: data.value.documents.length,
      },
    })
    data.value.documents.push(...res.documents)
  } catch (e) {
    toastError(e)
  } finally {
    loadingMore.value = false
  }
}
const loading = ref(false)
const departments = ref([])
const trees = reactive({ department: [], personal: [] })
const expanded = reactive(new Set())
const rules = ref(null)

async function load() {
  loading.value = true
  try {
    data.value = await api('/explorer', {
      query: { space: loc.value.space, department_id: loc.value.dept, folder_id: loc.value.folder },
    })
    data.value.location.breadcrumbs.forEach((b) => expanded.add(`${loc.value.space}:${b.id}`))
  } catch (e) {
    toastError(e)
    if (e.status === 404 || e.status === 403) go(loc.value.space, null, session.user.department.id)
  } finally {
    loading.value = false
  }
}

async function loadTrees() {
  try {
    const [d, p] = await Promise.all([
      api('/folders', { query: { space: 'department', department_id: loc.value.dept ?? session.user.department.id } }),
      api('/folders', { query: { space: 'personal' } }),
    ])
    trees.department = d.data
    trees.personal = p.data
    deptName.value = d.location.department?.name || ''
  } catch (e) {
    toastError(e)
  }
}

const deptName = ref('')
const refresh = () => Promise.all([load(), loadTrees()])

watch(
  () => route.query,
  (q, old) => {
    if (route.name !== 'explorer') return
    selection.clear()
    if (old && (q.dept !== old.dept)) loadTrees()
    load()
  }
)

// ------------------------------------------------------------------ pohon folder
function flatten(space) {
  const list = trees[space]
  const children = new Map()
  list.forEach((f) => {
    const key = f.parent_id ?? 0
    if (!children.has(key)) children.set(key, [])
    children.get(key).push(f)
  })
  const rows = []
  const walk = (parent, level) => {
    for (const f of children.get(parent) || []) {
      const hasChildren = children.has(f.id)
      rows.push({ folder: f, level, hasChildren })
      if (hasChildren && expanded.has(`${space}:${f.id}`)) walk(f.id, level + 1)
    }
  }
  walk(0, 1)
  return rows
}
const deptRows = computed(() => flatten('department'))
const personalRows = computed(() => flatten('personal'))

function toggle(space, id) {
  const key = `${space}:${id}`
  expanded.has(key) ? expanded.delete(key) : expanded.add(key)
}

// ------------------------------------------------------------------ item & seleksi
const items = computed(() => [
  ...data.value.folders.map((f) => ({ type: 'folder', id: f.id, key: 'f' + f.id, name: f.name, raw: f })),
  ...data.value.documents.map((d) => ({ type: 'document', id: d.id, key: 'd' + d.id, name: d.title, raw: d })),
])
const selection = reactive(new Set())
let anchor = null

const selectedItems = computed(() => items.value.filter((i) => selection.has(i.key)))
const canManage = (i) => (i.type === 'folder' ? i.raw.can_manage : i.raw.permissions.manage)
const canCopy = (i) => i.type === 'folder' || i.raw.permissions.download
const allManageable = computed(() => selectedItems.value.length > 0 && selectedItems.value.every(canManage))
const allCopyable = computed(() => selectedItems.value.length > 0 && selectedItems.value.every(canCopy))

function onRowClick(e, item) {
  if (e.shiftKey && anchor) {
    const keys = items.value.map((i) => i.key)
    const [a, b] = [keys.indexOf(anchor), keys.indexOf(item.key)].sort((x, y) => x - y)
    if (!(e.metaKey || e.ctrlKey)) selection.clear()
    keys.slice(a, b + 1).forEach((k) => selection.add(k))
    return
  }
  if (e.metaKey || e.ctrlKey) {
    selection.has(item.key) ? selection.delete(item.key) : selection.add(item.key)
  } else {
    selection.clear()
    selection.add(item.key)
  }
  anchor = item.key
}

function open(item) {
  if (item.type === 'folder') return go(loc.value.space, item.id)
  if (item.raw.previewable) window.open(`/api/documents/${item.id}/preview`, '_blank', 'noopener')
  else router.push(`/documents/${item.id}`)
}

// ------------------------------------------------------------------ clipboard
function copy(mode) {
  const list = selectedItems.value
  if (!list.length) return
  if (mode === 'cut' && !allManageable.value) return toast('Anda tidak berhak memindahkan sebagian item yang dipilih.', 'error')
  if (mode === 'copy' && !allCopyable.value) return toast('Dokumen "hanya lihat" tidak dapat disalin.', 'error')
  setClipboard(mode, list)
  toast(`${list.length} item ${mode === 'copy' ? 'disalin' : 'dipotong'}. Buka folder tujuan lalu tekan ${mod}V.`)
}

async function paste(target = currentTarget.value, mode = clipboard.mode === 'cut' ? 'move' : 'copy', list = clipboard.items) {
  if (!list.length) return
  try {
    const res = await api('/clipboard/paste', {
      method: 'POST',
      body: { mode, target, items: list.map(({ type, id }) => ({ type, id })) },
    })
    report(res, mode)
    if (mode === 'move' && list === clipboard.items) clearClipboard()
  } catch (e) {
    toastError(e)
  }
  refresh()
}

function report(res, mode) {
  const verb = mode === 'move' ? 'dipindahkan' : 'disalin'
  if (res.done) toast(`${res.done} item ${verb}.`)
  res.skipped.slice(0, 3).forEach((s) => toast(`${s.name ? '"' + s.name + '": ' : ''}${s.reason}`, 'error', 6000))
  if (res.skipped.length > 3) toast(`${res.skipped.length - 3} item lain dilewati.`, 'error', 6000)
  if (res.skipped_inside_folders) {
    toast(`${res.skipped_inside_folders} dokumen di dalam folder dilewati (tidak ada izin unduh).`, 'error', 6000)
  }
}

// ------------------------------------------------------------------ folder baru, ganti nama, hapus
const prompt = ref(null)

function newFolder() {
  prompt.value = {
    title: 'Folder Baru',
    label: 'Nama folder',
    initial: 'Folder Baru',
    confirmText: 'Buat',
    submit: async (name) => {
      try {
        const res = await api('/folders', {
          method: 'POST',
          body: { ...currentTarget.value, parent_id: currentTarget.value.folder_id, name },
        })
        toast(`Folder "${res.data.name}" dibuat.`)
        prompt.value = null
        if (loc.value.folder) expanded.add(`${loc.value.space}:${loc.value.folder}`)
        refresh()
      } catch (e) {
        toastError(e)
      }
    },
  }
}

function rename() {
  const [item] = selectedItems.value
  if (!item || selectedItems.value.length !== 1 || !canManage(item)) return
  prompt.value = {
    title: item.type === 'folder' ? 'Ganti Nama Folder' : 'Ganti Judul Dokumen',
    label: item.type === 'folder' ? 'Nama folder' : 'Judul dokumen',
    initial: item.name,
    confirmText: 'Simpan',
    submit: async (name) => {
      try {
        if (item.type === 'folder') await api(`/folders/${item.id}`, { method: 'PUT', body: { name } })
        else await api(`/documents/${item.id}/rename`, { method: 'PUT', body: { title: name } })
        prompt.value = null
        refresh()
      } catch (e) {
        toastError(e)
      }
    },
  }
}

async function removeSelected() {
  const list = selectedItems.value
  if (!list.length || !allManageable.value) return
  const folders = list.filter((i) => i.type === 'folder').length
  const msg =
    list.length === 1
      ? `Pindahkan "${list[0].name}" ke Sampah?`
      : `Pindahkan ${list.length} item ke Sampah?`
  if (!confirm(`${msg}${folders ? '\nSubfolder dan dokumen di dalam folder ikut dipindahkan.' : ''}\nItem dipindahkan ke Sampah dan masih bisa dipulihkan.`)) return
  let ok = 0
  for (const i of list) {
    try {
      await api(i.type === 'folder' ? `/folders/${i.id}` : `/documents/${i.id}`, { method: 'DELETE' })
      ok++
    } catch (e) {
      toastError(e)
    }
  }
  if (ok) toast(`${ok} item dipindahkan ke Sampah.`)
  selection.clear()
  refresh()
}

function download() {
  selectedItems.value
    .filter((i) => i.type === 'document' && i.raw.permissions.download)
    .forEach((i, n) => {
      setTimeout(() => {
        const a = document.createElement('a')
        a.href = `/api/documents/${i.id}/download`
        a.download = ''
        document.body.appendChild(a)
        a.click()
        a.remove()
      }, n * 400)
    })
}

function uploadPage() {
  const crumbs = data.value.location?.breadcrumbs || []
  router.push({
    name: 'upload',
    query: {
      space: loc.value.space,
      department_id: loc.value.space === 'department' ? loc.value.dept : undefined,
      folder_id: loc.value.folder || undefined,
      label: [rootLabel.value, ...crumbs.map((c) => c.name)].join(' / '),
    },
  })
}

// ------------------------------------------------------------------ menu klik kanan
const menu = ref(null)
const emailDoc = ref(null)
const styleFolder = ref(null)

function onRowContext(e, item) {
  if (!selection.has(item.key)) {
    selection.clear()
    selection.add(item.key)
  }
  const one = selectedItems.value.length === 1
  const hasDocs = selectedItems.value.some((i) => i.type === 'document')
  menu.value = {
    x: e.clientX,
    y: e.clientY,
    items: [
      { label: 'Buka', shortcut: 'Enter', action: () => open(item), disabled: !one },
      ...(hasDocs ? [{ label: 'Unduh', action: download, disabled: !selectedItems.value.some((i) => i.type === 'document' && i.raw.permissions.download) }] : []),
      { divider: true },
      { label: 'Salin', shortcut: mod + 'C', action: () => copy('copy'), disabled: !allCopyable.value },
      { label: 'Potong', shortcut: mod + 'X', action: () => copy('cut'), disabled: !allManageable.value },
      { label: 'Tempel', shortcut: mod + 'V', action: () => paste(), disabled: !clipboard.items.length },
      { divider: true },
      { label: 'Ganti nama', shortcut: 'F2', action: rename, disabled: !one || !allManageable.value },
      ...(one && item.type === 'folder' ? [{ label: 'Warna & label…', action: () => (styleFolder.value = item.raw), disabled: !item.raw.can_manage }] : []),
      ...(one && item.type === 'document' ? [
        { label: 'Kirim lewat email…', action: () => (emailDoc.value = item.raw), disabled: !item.raw.permissions.download },
        { label: 'Properti & hak akses', action: () => router.push(`/documents/${item.id}`) },
      ] : []),
      { label: 'Pindahkan ke Sampah', shortcut: isMac ? '⌘⌫' : 'Del', action: removeSelected, disabled: !allManageable.value, danger: true },
    ],
  }
}

function onBlankContext(e) {
  selection.clear()
  menu.value = {
    x: e.clientX,
    y: e.clientY,
    items: [
      { label: 'Folder baru', action: newFolder },
      { label: 'Upload dokumen…', action: uploadPage },
      { divider: true },
      { label: `Tempel${clipboard.items.length ? ` (${clipboard.items.length})` : ''}`, shortcut: mod + 'V', action: () => paste(), disabled: !clipboard.items.length },
      { label: 'Muat ulang', action: refresh },
    ],
  }
}

// ------------------------------------------------------------------ keyboard
function onKey(e) {
  if (prompt.value || document.querySelector('.modal-backdrop')) return
  const tag = (e.target.tagName || '').toLowerCase()
  if (['input', 'textarea', 'select'].includes(tag) || e.target.isContentEditable) return
  const cmd = e.metaKey || e.ctrlKey
  const k = e.key.toLowerCase()

  if (cmd && k === 'c') { e.preventDefault(); copy('copy') }
  else if (cmd && k === 'x') { e.preventDefault(); copy('cut') }
  else if (cmd && k === 'v') { e.preventDefault(); paste() }
  else if (cmd && k === 'a') { e.preventDefault(); items.value.forEach((i) => selection.add(i.key)) }
  else if (e.key === 'Delete' || (cmd && e.key === 'Backspace')) { e.preventDefault(); removeSelected() }
  else if (e.key === 'F2') { e.preventDefault(); rename() }
  else if (e.key === 'Enter' && selectedItems.value.length === 1) { e.preventDefault(); open(selectedItems.value[0]) }
  else if (e.key === 'Escape') { selection.clear(); menu.value = null }
  else if (e.key === 'Backspace' && loc.value.folder) {
    e.preventDefault()
    const crumbs = data.value.location.breadcrumbs
    go(loc.value.space, crumbs.length > 1 ? crumbs[crumbs.length - 2].id : null)
  }
}

// ------------------------------------------------------------------ drag & drop
const dropKey = ref(null)
const osDragging = ref(false)
let osDragDepth = 0

function onDragStart(e, item) {
  if (!selection.has(item.key)) {
    selection.clear()
    selection.add(item.key)
  }
  const list = selectedItems.value.map(({ type, id, name }) => ({ type, id, name }))
  e.dataTransfer.setData(DRAG_TYPE, JSON.stringify(list))
  e.dataTransfer.effectAllowed = 'copyMove'
}

const isInternal = (e) => e.dataTransfer.types.includes(DRAG_TYPE)
const isFiles = (e) => e.dataTransfer.types.includes('Files')

function onDragOverTarget(e, key) {
  if (!isInternal(e) && !isFiles(e)) return
  e.preventDefault()
  e.stopPropagation()
  e.dataTransfer.dropEffect = isFiles(e) || e.altKey || e.ctrlKey ? 'copy' : 'move'
  dropKey.value = key
}

function onDragLeaveTarget(key) {
  if (dropKey.value === key) dropKey.value = null
}

async function onDropTarget(e, target) {
  e.preventDefault()
  e.stopPropagation()
  dropKey.value = null
  osDragging.value = false
  osDragDepth = 0
  if (isInternal(e)) {
    const list = JSON.parse(e.dataTransfer.getData(DRAG_TYPE) || '[]')
    // Jangan menjatuhkan folder ke dirinya sendiri.
    const filtered = list.filter((i) => !(i.type === 'folder' && target.folder_id === i.id))
    if (filtered.length) paste(target, e.altKey || e.ctrlKey ? 'copy' : 'move', filtered)
  } else if (isFiles(e)) {
    uploadFromDrop(e.dataTransfer, target)
  }
}

// Area isi folder: hanya untuk file dari komputer (overlay "lepaskan untuk mengunggah").
function onPaneDragEnter(e) {
  if (!isFiles(e)) return
  osDragDepth++
  osDragging.value = true
}
function onPaneDragLeave(e) {
  if (!isFiles(e)) return
  osDragDepth = Math.max(0, osDragDepth - 1)
  if (!osDragDepth) osDragging.value = false
}
function onPaneDragOver(e) {
  if (isFiles(e)) {
    e.preventDefault()
    e.dataTransfer.dropEffect = 'copy'
  }
}
function onPaneDrop(e) {
  if (!isFiles(e)) return
  onDropTarget(e, currentTarget.value)
}

// ------------------------------------------------------------------ upload dari komputer (file & folder)
const uploads = ref([])
const uploading = ref(false)
const MAX_DROP_FILES = 500

function uploadFromDrop(dt, target) {
  // Entry harus diambil sinkron di dalam event drop.
  const entries = [...(dt.items || [])]
    .filter((i) => i.kind === 'file')
    .map((i) => (i.webkitGetAsEntry ? i.webkitGetAsEntry() : null))
  if (entries.length && entries.every(Boolean)) runUpload(entries, target, true)
  else runUpload([...dt.files], target, false)
}

const readEntries = (reader) => new Promise((res, rej) => reader.readEntries(res, rej))
const entryFile = (entry) => new Promise((res, rej) => entry.file(res, rej))

async function runUpload(list, target, isEntries) {
  rules.value ??= (await api('/upload-rules')).data
  uploading.value = true
  let count = 0

  const uploadOne = async (file, tgt) => {
    if (++count > MAX_DROP_FILES) return
    const row = reactive({ name: file.name, progress: 0, status: 'menunggu', error: '' })
    uploads.value.push(row)
    const ext = (file.name.split('.').pop() || '').toLowerCase()
    if (!rules.value.allowed_extensions.includes(ext)) {
      Object.assign(row, { status: 'gagal', error: `Tipe .${ext} tidak diizinkan` })
      return
    }
    if (file.size > rules.value.max_bytes) {
      Object.assign(row, { status: 'gagal', error: `Melebihi ${rules.value.max_mb} MB` })
      return
    }
    const fd = new FormData()
    fd.append('file', file)
    fd.append('title', file.name.replace(/\.[^.]+$/, ''))
    fd.append('visibility', tgt.space === 'department' ? 'department' : 'private')
    fd.append('allow_download', '1')
    fd.append('space', tgt.space)
    if (tgt.department_id) fd.append('department_id', tgt.department_id)
    if (tgt.folder_id) fd.append('folder_id', tgt.folder_id)
    row.status = 'mengunggah'
    try {
      const res = await uploadDocument(fd, (p) => {
        row.progress = p
        if (p >= 100 && rules.value.antivirus) row.status = 'memindai'
      })
      Object.assign(row, { status: 'selesai', progress: 100, scan: res.data.scan?.status })
    } catch (e) {
      Object.assign(row, { status: 'gagal', error: e.errors?.file || e.message })
    }
  }

  const walk = async (entry, tgt) => {
    if (entry.isFile) return uploadOne(await entryFile(entry), tgt)
    // Folder dari komputer → buat folder yang sama di aplikasi, lalu isi.
    const res = await api('/folders', { method: 'POST', body: { ...tgt, parent_id: tgt.folder_id, name: entry.name } })
    const inner = { ...tgt, folder_id: res.data.id }
    const reader = entry.createReader()
    let batch
    do {
      batch = await readEntries(reader)
      for (const child of batch) await walk(child, inner)
    } while (batch.length)
  }

  try {
    for (const item of list) {
      if (isEntries) await walk(item, target)
      else await uploadOne(item, target)
    }
  } catch (e) {
    toastError(e)
  }
  if (count > MAX_DROP_FILES) toast(`Maksimal ${MAX_DROP_FILES} file per sekali seret.`, 'error')
  uploading.value = false
  refresh()
}

const uploadSummary = computed(() => {
  const done = uploads.value.filter((u) => u.status === 'selesai').length
  const failed = uploads.value.filter((u) => u.status === 'gagal').length
  return { done, failed, total: uploads.value.length }
})

// ------------------------------------------------------------------ tampilan
const rootLabel = computed(() =>
  loc.value.space === 'personal' ? 'Folder Saya' : data.value.location?.department?.name || deptName.value || 'Department'
)

function changeDept(e) {
  go('department', null, Number(e.target.value))
}

onMounted(async () => {
  window.addEventListener('keydown', onKey)
  refresh()
  if (isSuper) departments.value = (await api('/directory')).departments
})
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <div class="explorer">
    <!-- ================= Pohon folder ================= -->
    <aside class="tree-pane">
      <div class="tree-section">
        <div class="tree-head">
          <span>Department</span>
          <select v-if="isSuper" :value="loc.dept ?? session.user.department.id" class="tree-dept" @change="changeDept">
            <option v-for="d in departments" :key="d.id" :value="d.id">{{ d.code }}</option>
          </select>
        </div>
        <div
          class="tree-row root"
          :class="{ active: loc.space === 'department' && !loc.folder, drop: dropKey === 'tree:d:root' }"
          @click="go('department', null)"
          @dragover="onDragOverTarget($event, 'tree:d:root')"
          @dragleave="onDragLeaveTarget('tree:d:root')"
          @drop="onDropTarget($event, targetOf('department', null, loc.dept ?? session.user.department.id))"
        >
          <span class="twisty"></span><span class="ico-folder dept"></span>
          <span class="tree-label">{{ loc.space === 'department' ? rootLabel : deptName || 'Department' }}</span>
        </div>
        <div
          v-for="r in deptRows"
          :key="'d' + r.folder.id"
          class="tree-row"
          :style="{ paddingLeft: 8 + r.level * 14 + 'px' }"
          :class="{ active: loc.space === 'department' && loc.folder === r.folder.id, drop: dropKey === 'tree:d:' + r.folder.id }"
          @click="go('department', r.folder.id)"
          @dragover="onDragOverTarget($event, 'tree:d:' + r.folder.id)"
          @dragleave="onDragLeaveTarget('tree:d:' + r.folder.id)"
          @drop="onDropTarget($event, targetOf('department', r.folder.id, loc.dept ?? session.user.department.id))"
        >
          <span class="twisty" @click.stop="toggle('department', r.folder.id)">
            {{ r.hasChildren ? (expanded.has('department:' + r.folder.id) ? '▾' : '▸') : '' }}
          </span>
          <span class="ico-folder" :style="{ background: folderHex(r.folder) }"></span>
          <span class="tree-label">{{ r.folder.name }}</span>
          <span v-if="r.folder.label" class="tree-dot" :style="{ background: folderHex(r.folder) }" :title="r.folder.label"></span>
        </div>
      </div>

      <div class="tree-section">
        <div class="tree-head"><span>Pribadi</span></div>
        <div
          class="tree-row root"
          :class="{ active: loc.space === 'personal' && !loc.folder, drop: dropKey === 'tree:p:root' }"
          @click="go('personal', null)"
          @dragover="onDragOverTarget($event, 'tree:p:root')"
          @dragleave="onDragLeaveTarget('tree:p:root')"
          @drop="onDropTarget($event, targetOf('personal', null))"
        >
          <span class="twisty"></span><span class="ico-folder personal"></span>
          <span class="tree-label">Folder Saya</span>
        </div>
        <div
          v-for="r in personalRows"
          :key="'p' + r.folder.id"
          class="tree-row"
          :style="{ paddingLeft: 8 + r.level * 14 + 'px' }"
          :class="{ active: loc.space === 'personal' && loc.folder === r.folder.id, drop: dropKey === 'tree:p:' + r.folder.id }"
          @click="go('personal', r.folder.id)"
          @dragover="onDragOverTarget($event, 'tree:p:' + r.folder.id)"
          @dragleave="onDragLeaveTarget('tree:p:' + r.folder.id)"
          @drop="onDropTarget($event, targetOf('personal', r.folder.id))"
        >
          <span class="twisty" @click.stop="toggle('personal', r.folder.id)">
            {{ r.hasChildren ? (expanded.has('personal:' + r.folder.id) ? '▾' : '▸') : '' }}
          </span>
          <span class="ico-folder" :style="{ background: folderHex(r.folder) }"></span>
          <span class="tree-label">{{ r.folder.name }}</span>
          <span v-if="r.folder.label" class="tree-dot" :style="{ background: folderHex(r.folder) }" :title="r.folder.label"></span>
        </div>
      </div>
    </aside>

    <!-- ================= Isi folder ================= -->
    <section
      class="files-pane"
      @dragenter="onPaneDragEnter"
      @dragleave="onPaneDragLeave"
      @dragover="onPaneDragOver"
      @drop="onPaneDrop"
    >
      <header class="files-head">
        <nav class="crumbs">
          <a
            :class="{ drop: dropKey === 'crumb:root' }"
            @click="go(loc.space, null)"
            @dragover="onDragOverTarget($event, 'crumb:root')"
            @dragleave="onDragLeaveTarget('crumb:root')"
            @drop="onDropTarget($event, targetOf(loc.space, null))"
          >{{ rootLabel }}</a>
          <template v-for="c in data.location?.breadcrumbs || []" :key="c.id">
            <span class="sep">›</span>
            <a
              :class="{ drop: dropKey === 'crumb:' + c.id }"
              @click="go(loc.space, c.id)"
              @dragover="onDragOverTarget($event, 'crumb:' + c.id)"
              @dragleave="onDragLeaveTarget('crumb:' + c.id)"
              @drop="onDropTarget($event, targetOf(loc.space, c.id))"
            >{{ c.name }}</a>
          </template>
        </nav>
        <div class="files-actions">
          <button class="btn sm" @click="newFolder">+ Folder Baru</button>
          <button class="btn sm primary" @click="uploadPage">Upload</button>
        </div>
      </header>

      <div class="files-toolbar">
        <template v-if="selection.size">
          <span class="muted">{{ selection.size }} dipilih</span>
          <button class="btn sm" :disabled="!allCopyable" @click="copy('copy')">Salin</button>
          <button class="btn sm" :disabled="!allManageable" @click="copy('cut')">Potong</button>
          <button class="btn sm" :disabled="selection.size !== 1 || !allManageable" @click="rename">Ganti nama</button>
          <button class="btn sm danger" :disabled="!allManageable" @click="removeSelected">Hapus</button>
        </template>
        <span v-else class="muted hint">
          Klik kanan untuk menu · {{ mod }}C / {{ mod }}X / {{ mod }}V · seret item ke folder untuk memindah
          (tahan {{ isMac ? '⌥ Option' : 'Ctrl' }} untuk menyalin) · seret file/folder dari komputer untuk upload
        </span>
        <span class="grow"></span>
        <button v-if="clipboard.items.length" class="btn sm" @click="paste()">
          Tempel {{ clipboard.items.length }} item ({{ clipboard.mode === 'cut' ? 'pindah' : 'salin' }})
        </button>
      </div>

      <div class="files-body" @click.self="selection.clear()" @contextmenu.prevent.self="onBlankContext">
        <table class="files-table" @contextmenu.prevent.self="onBlankContext">
          <thead>
            <tr>
              <th>Nama</th>
              <th>Pemilik</th>
              <th>Akses</th>
              <th class="num">Ukuran</th>
              <th>Diubah</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="item in items"
              :key="item.key"
              draggable="true"
              :class="{
                selected: selection.has(item.key),
                cut: clipboard.mode === 'cut' && clipboard.items.some((c) => c.type === item.type && c.id === item.id),
                drop: dropKey === item.key,
              }"
              @click="onRowClick($event, item)"
              @dblclick="open(item)"
              @contextmenu.prevent="onRowContext($event, item)"
              @dragstart="onDragStart($event, item)"
              @dragover="item.type === 'folder' && onDragOverTarget($event, item.key)"
              @dragleave="onDragLeaveTarget(item.key)"
              @drop="item.type === 'folder' && onDropTarget($event, targetOf(loc.space, item.id))"
            >
              <td>
                <div class="name-cell">
                  <span v-if="item.type === 'folder'" class="ico-folder" :style="{ background: folderHex(item.raw) }"></span>
                  <span v-else class="ext">{{ item.raw.extension }}</span>
                  <span class="item-name">{{ item.name }}</span>
                  <span v-if="item.type === 'folder' && item.raw.label" class="folder-label" :style="{ '--c': folderHex(item.raw) }">{{ item.raw.label }}</span>
                </div>
              </td>
              <td>{{ item.type === 'document' ? item.raw.owner.name : '' }}</td>
              <td>
                <template v-if="item.type === 'document'">
                  <VisibilityBadge :value="item.raw.visibility" />
                  <span v-if="item.raw.scan?.status === 'infected'" class="badge quarantine">Karantina</span>
                  <small v-if="!item.raw.permissions.download" class="muted"> · lihat</small>
                </template>
                <span v-else class="muted">Folder</span>
              </td>
              <td class="num">{{ item.type === 'document' ? formatBytes(item.raw.size_bytes) : '' }}</td>
              <td>{{ formatDate(item.raw.updated_at) }}</td>
            </tr>
          </tbody>
        </table>

        <div v-if="data.documents.length < data.documents_total" class="load-more">
          <button class="btn sm" :disabled="loadingMore" @click="loadMore">
            {{ loadingMore ? 'Memuat…' : `Tampilkan lebih banyak (${data.documents_total - data.documents.length} dokumen lagi)` }}
          </button>
        </div>

        <div v-if="!loading && !items.length" class="files-empty" @contextmenu.prevent="onBlankContext">
          <div class="ico-folder big"></div>
          <p><strong>Folder ini kosong</strong></p>
          <p class="muted">Seret file atau folder dari komputer ke sini untuk mengunggah, atau klik kanan untuk membuat folder.</p>
        </div>
      </div>

      <div v-if="osDragging" class="drop-overlay">
        <div>
          <strong>Lepaskan untuk mengunggah</strong>
          <span>ke {{ [rootLabel, ...(data.location?.breadcrumbs || []).map((c) => c.name)].join(' / ') }}</span>
        </div>
      </div>
    </section>

    <!-- ================= Panel upload ================= -->
    <div v-if="uploads.length" class="upload-panel">
      <header>
        <strong>
          {{ uploading ? 'Mengunggah…' : 'Upload selesai' }}
          ({{ uploadSummary.done }}/{{ uploadSummary.total }}<template v-if="uploadSummary.failed">, {{ uploadSummary.failed }} gagal</template>)
        </strong>
        <button v-if="!uploading" class="icon-btn" title="Tutup" @click="uploads = []">✕</button>
      </header>
      <ul>
        <li v-for="(u, i) in uploads" :key="i" :class="u.status">
          <span class="u-name" :title="u.name">{{ u.name }}</span>
          <span v-if="u.status === 'mengunggah'" class="u-progress"><i :style="{ width: u.progress + '%' }"></i></span>
          <span v-else-if="u.status === 'memindai'" class="u-scan">Memindai virus…</span>
          <span v-else-if="u.status === 'gagal' && /virus/i.test(u.error)" class="u-error" :title="u.error">✕ Virus terdeteksi</span>
          <span v-else-if="u.status === 'gagal'" class="u-error" :title="u.error">{{ u.error }}</span>
          <span v-else-if="u.status === 'selesai' && u.scan === 'clean'" class="u-safe" title="Sudah discan antivirus, tidak ada virus">✓ Aman</span>
          <span v-else-if="u.status === 'selesai' && u.scan === 'pending'" class="u-status" title="Scan antivirus menyusul">✓ scan menyusul</span>
          <span v-else class="u-status">{{ u.status === 'selesai' ? '✓' : '…' }}</span>
        </li>
      </ul>
    </div>

    <SendEmailModal v-if="emailDoc" :doc="emailDoc" @close="emailDoc = null" />
    <FolderStyleModal v-if="styleFolder" :folder="styleFolder" @close="styleFolder = null" @saved="styleFolder = null; refresh()" />
    <ContextMenu v-if="menu" :x="menu.x" :y="menu.y" :items="menu.items" @close="menu = null" />
    <PromptModal
      v-if="prompt"
      :title="prompt.title"
      :label="prompt.label"
      :initial="prompt.initial"
      :confirm-text="prompt.confirmText"
      @submit="prompt.submit"
      @close="prompt = null"
    />
  </div>
</template>
