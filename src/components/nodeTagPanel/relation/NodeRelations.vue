<script setup lang="ts">
import Button from 'primevue/button'
import { useI18n } from 'vue-i18n'
import type { NodeGroup } from '../../../stores/nodeGroups'
import TagTable from '../TagTable.vue'

defineProps<{ groups: NodeGroup[]; canEdit: boolean }>()
const emit = defineEmits<{ edit: [group: NodeGroup] }>()

const { t } = useI18n()
</script>

<template>
  <section class="relations-section node-relations-section" :aria-label="t('nodeEditor.nodeRelations')">
    <div v-for="group in groups" :key="group.id" class="node-relation">
      <div class="node-relation-heading">
        <span>{{ group.name ?? '' }}</span>
        <Button
          v-if="canEdit"
          :aria-label="t('nodeEditor.editRelation')"
          icon="pi pi-pencil"
          text
          severity="secondary"
          @click="emit('edit', group)"
        />
      </div>
      <TagTable v-if="group.tags.length > 0" :entries="group.tags" />
    </div>
  </section>
</template>

<style scoped>
.node-relations-section {
  margin-bottom: 0.5rem;
}

.node-relation {
  padding: 0.25rem 0;
  border-bottom: 1px solid var(--p-content-border-color);
}

.node-relation-heading {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 0.375rem;
  color: var(--p-text-muted-color);
}

.node-relation-heading .p-button {
  width: 1.5rem;
  height: 1.5rem;
}
</style>
