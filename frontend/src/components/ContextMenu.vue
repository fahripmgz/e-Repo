<script setup>
// Menu klik kanan. items: [{ label, shortcut?, action, disabled?, danger? } | { divider: true }]
import { computed, onBeforeUnmount, onMounted } from 'vue'

const props = defineProps({
  x: { type: Number, required: true },
  y: { type: Number, required: true },
  items: { type: Array, required: true },
})
const emit = defineEmits(['close'])

const style = computed(() => {
  const width = 230
  const height = props.items.length * 34
  return {
    left: Math.min(props.x, window.innerWidth - width - 8) + 'px',
    top: Math.min(props.y, window.innerHeight - height - 8) + 'px',
  }
})

function run(item) {
  if (item.disabled) return
  emit('close')
  item.action()
}

const close = () => emit('close')
onMounted(() => {
  setTimeout(() => {
    window.addEventListener('mousedown', close)
    window.addEventListener('blur', close)
    window.addEventListener('resize', close)
  })
})
onBeforeUnmount(() => {
  window.removeEventListener('mousedown', close)
  window.removeEventListener('blur', close)
  window.removeEventListener('resize', close)
})
</script>

<template>
  <ul class="ctx-menu" :style="style" role="menu" @mousedown.stop @contextmenu.prevent>
    <template v-for="(item, i) in items" :key="i">
      <li v-if="item.divider" class="divider" role="separator"></li>
      <li
        v-else
        role="menuitem"
        :class="{ disabled: item.disabled, danger: item.danger }"
        @click="run(item)"
      >
        <span>{{ item.label }}</span>
        <kbd v-if="item.shortcut">{{ item.shortcut }}</kbd>
      </li>
    </template>
  </ul>
</template>
