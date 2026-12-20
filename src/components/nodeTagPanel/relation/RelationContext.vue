<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { GroupMember } from '../../../stores/nodeGroups'
import TagTable from '../TagTable.vue'
import OsmTagDetails from './OsmTagDetails.vue'
import type { RelationParentTags } from '../useNodeTagContext'

defineProps<{ namedMembers: GroupMember[]; parentTagGroups: RelationParentTags[]; show: boolean }>()

const { t } = useI18n()
</script>

<template>
  <section v-if="namedMembers.length > 0" v-show="show" class="relations-section members-section" :aria-label="t('relationEditor.members')">
    <ul class="member-list">
      <li v-for="member in namedMembers" :key="member.id" class="member-item">
        <span>{{ member.name }}</span>
      </li>
    </ul>
  </section>

  <!-- A parent's name labels both its raw OSM tags and its custom tags. -->
  <section v-if="parentTagGroups.length > 0" v-show="show" class="relations-section parent-tags-section" :aria-label="t('relationEditor.parentTags')">
    <div v-for="group in parentTagGroups" :key="group.key" class="parent-node">
      <span class="parent-node-name" :title="group.name">{{ group.name }}</span>
      <OsmTagDetails v-if="group.osmTagEntries.length > 0" :entries="group.osmTagEntries" />
      <TagTable v-if="group.customTags.length > 0" :entries="group.customTags" />
    </div>
  </section>
</template>

<style scoped>
.relations-section {
  margin-bottom: 0.5rem;
}

.member-list {
  list-style: none;
  padding: 0;
  margin: 0;
}

.member-item,
.parent-node {
  padding: 0.25rem 0;
  border-bottom: 1px solid var(--p-content-border-color);
}

.member-item {
  display: flex;
  flex-direction: column;
  overflow-wrap: anywhere;
}

.parent-node-name {
  display: block;
  color: var(--p-text-muted-color);
  overflow-wrap: anywhere;
}
</style>
