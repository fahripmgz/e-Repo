<script setup>
import { VISIBILITY } from '../utils.js'
defineProps({ value: { type: String, required: true } })
</script>

<template>
  <span class="badge" :class="'vis-' + value" :title="VISIBILITY[value]?.hint">{{ VISIBILITY[value]?.label || value }}</span>
</template>
