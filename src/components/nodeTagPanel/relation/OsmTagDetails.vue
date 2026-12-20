<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { TagEntry } from '../../../stores/userNodes'
import TagTable from '../TagTable.vue'

defineProps<{ entries: TagEntry[] }>()

const { t } = useI18n()
</script>

<template>
  <!-- Raw OSM tags start collapsed so the editor stays compact. -->
  <details class="collapsible-tags">
    <summary class="section-title">{{ t('nodeEditor.osmTags') }}</summary>
    <TagTable :entries="entries" />
  </details>
</template>

<style scoped>
.section-title {
  margin: 0 0 0.25rem;
  font-size: 0.65rem;
  font-weight: 600;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: var(--p-text-muted-color);
}

.collapsible-tags summary {
  display: flex;
  align-items: center;
  gap: 0.25rem;
  cursor: pointer;
  list-style: none;
  user-select: none;
}

.collapsible-tags summary::-webkit-details-marker {
  display: none;
}

.collapsible-tags summary::after {
  content: '›';
  line-height: 1;
  color: var(--p-text-muted-color);
  transition: rotate 0.15s ease;
}

.collapsible-tags[open] summary::after {
  rotate: 90deg;
}

.collapsible-tags .tag-table-scroll {
  margin-top: 0.25rem;
}
</style>
