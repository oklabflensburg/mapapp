<script setup lang="ts">
import { computed, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Drawer from 'primevue/drawer'
import { isAspectRowEditable } from '../lib/crossSection'
import type { NodeCreationInput } from '../map/nodeCreation'
import { useAuthStore } from '../stores/auth'
import { useEditingCatalogStore } from '../stores/editingCatalog'
import { useNodeGroupsStore, type NodeGroup } from '../stores/nodeGroups'
import { useUserNodesStore } from '../stores/userNodes'
import CrossSectionComposer from './CrossSectionComposer.vue'
import DrawerResizeHandle from './DrawerResizeHandle.vue'
import ObservationEditor from './ObservationEditor.vue'
import TagTable from './TagTable.vue'
import NodeRelations from './nodeTagPanel/NodeRelations.vue'
import OsmTagDetails from './nodeTagPanel/OsmTagDetails.vue'
import RelationContext from './nodeTagPanel/RelationContext.vue'
import type { NodeTagPanelProps } from './nodeTagPanel/types'
import { useNodeTagContext } from './nodeTagPanel/useNodeTagContext'
import { useNodeTagDraft } from './nodeTagPanel/useNodeTagDraft'
import { useNodeTagSave } from './nodeTagPanel/useNodeTagSave'
import { useObservationWizard } from './nodeTagPanel/useObservationWizard'

const props = defineProps<NodeTagPanelProps>()
const emit = defineEmits<{
  'update:visible': [visible: boolean]
  'edit-relation': [group: NodeGroup]
  create: [input: NodeCreationInput]
  'saved-relation': [group: NodeGroup]
}>()

const { t } = useI18n()
const auth = useAuthStore()
const catalog = useEditingCatalogStore()
const userNodes = useUserNodesStore()
const nodeGroups = useNodeGroupsStore()

const { isRelation, nodeRelations, osmTagEntries, namedMembers, relationParentTagGroups, headerLabel, observationMembers } = useNodeTagContext(props)
const draft = useNodeTagDraft(props, nodeRelations)
const { rows, observationRows, aspectRows, saveAttempted, hasIncompleteTags } = draft
const { save, saveCreation, saving } = useNodeTagSave(props, draft, observationMembers, {
  create: input => emit('create', input),
  savedRelation: relation => emit('saved-relation', relation),
  close: () => emit('update:visible', false),
})
const { step: wizardStep, busy: wizardBusy, saveFailed: wizardSaveFailed, submit: saveWizardObservation } =
  useObservationWizard(props, draft, observationMembers, saveCreation)

watch(() => props.visible, visible => { if (visible) void catalog.load() }, { immediate: true })

const composer = useTemplateRef<InstanceType<typeof CrossSectionComposer>>('composer')
const showFooter = computed(() => !wizardStep.value
  || (props.creation && wizardStep.value === 'type' && !composer.value?.hasDraftValues))
const hasEditableAspects = computed(() => aspectRows.value.some(row => isAspectRowEditable(row, catalog.aspectTypes)))

function close(): void {
  if (!wizardBusy.value) emit('update:visible', false)
}
</script>

<template>
  <Drawer
    :visible="visible"
    position="bottom"
    class="map-editor"
    :show-close-icon="!wizardBusy"
    :close-button-props="{ 'aria-label': t('nodeEditor.closePanel'), severity: 'secondary', text: true, rounded: true }"
    :close-on-escape="!wizardBusy"
    :modal="false"
    :dismissable="false"
    @update:visible="emit('update:visible', $event)"
  >
    <template #header>
      <div class="panel-title" :title="headerLabel">{{ headerLabel }}</div>
    </template>
    <DrawerResizeHandle />
    <p v-if="creation?.failed" class="save-error" role="alert">{{ t('map.create.failed') }}</p>
    <p v-if="wizardSaveFailed" class="save-error" role="alert">{{ t('nodeEditor.saveFailed') }}</p>
    <fieldset :disabled="wizardBusy || saving" class="editor-fields">
      <RelationContext
        v-if="isRelation"
        :named-members="namedMembers"
        :parent-tag-groups="relationParentTagGroups"
        :show="!wizardStep"
      />
      <NodeRelations
        v-if="!creation && !isRelation"
        :groups="nodeRelations"
        :can-edit="auth.canEdit"
        @edit="emit('edit-relation', $event)"
      />

      <section v-if="osmTagEntries.length > 0" v-show="!wizardStep" class="osm-tags-section">
        <OsmTagDetails :entries="osmTagEntries" />
      </section>

      <section v-if="!creation" v-show="!wizardStep" class="custom-tags-section">
        <p v-if="!auth.canEdit" class="empty-hint">{{ t('nodeEditor.loginRequired') }}</p>
        <!-- Admin approval makes these rows read-only in the map editor. -->
        <TagTable v-if="rows.length > 0" :entries="rows" />
        <p v-if="userNodes.saveFailed || nodeGroups.saveFailed" class="save-error" role="alert">
          {{ t(userNodes.saveConflict || nodeGroups.saveConflict ? 'nodeEditor.translationConflict' : 'nodeEditor.saveFailed') }}
        </p>
      </section>

      <section
        v-if="creation || (isRelation && (auth.canEdit || hasEditableAspects))"
        class="cross-section-section"
        :aria-label="t('crossSection.title')"
      >
        <h4 v-if="!creation && !wizardStep" class="section-title">{{ t('crossSection.title') }}</h4>
        <CrossSectionComposer
          :key="creation ? 'creation' : relation?.id"
          ref="composer"
          v-model="aspectRows"
          v-model:step="wizardStep"
          :auto-open-wizard="!!creation"
          :readonly="!creation && !auth.canEdit"
          :saving="wizardBusy"
          :save-failed="wizardSaveFailed || creation?.failed"
          @submit="saveWizardObservation"
        />
      </section>

      <ObservationEditor
        v-if="!creation"
        v-show="!wizardStep"
        v-model="observationRows"
        v-model:save-attempted="saveAttempted"
        :node="node"
        :plain="isRelation"
        :approved-rows="rows"
      />
    </fieldset>

    <template v-if="showFooter" #footer>
      <!-- Validation appears after a save attempt so a newly added row can start blank. -->
      <p v-if="auth.canEdit && saveAttempted && hasIncompleteTags" class="save-error" role="alert">{{ t('nodeEditor.requiredTagFields') }}</p>
      <Button :label="t(creation ? 'map.create.abort' : 'nodeEditor.cancel')" :disabled="creation?.saving" text severity="secondary" @click="close" />
      <Button
        v-if="auth.canEdit"
        class="observation-primary-action"
        :label="t(creation?.failed ? 'map.create.retry' : 'nodeEditor.save')"
        :loading="creation ? creation.saving : saving || (isRelation ? nodeGroups.saving : userNodes.saving || nodeGroups.saving)"
        :disabled="creation?.count === 0"
        @click="save"
      />
    </template>
  </Drawer>
</template>

<style scoped>
.editor-fields {
  border: 0;
  padding: 0;
  margin: 0;
  min-width: 0;
}

.section-title {
  margin: 0 0 0.25rem;
  font-size: 0.65rem;
  font-weight: 600;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: var(--p-text-muted-color);
}

.osm-tags-section,
.cross-section-section,
.custom-tags-section {
  margin-bottom: 0.5rem;
}

.custom-tags-section {
  margin-top: 0.25rem;
}

.empty-hint {
  margin: 0 0 0.25rem;
  color: var(--p-text-muted-color);
}

.save-error {
  margin: 0.375rem 0 0;
  color: var(--p-red-500);
}
</style>
