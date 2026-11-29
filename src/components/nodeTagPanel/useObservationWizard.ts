import { computed, ref, watch, type Ref } from 'vue'
import { aspectTagKey, crossSectionTags, type AspectRow, type ObservationWizardStep } from '../../lib/crossSection'
import { splitRelationRangeDraft } from '../../lib/tagDrafts'
import { useNodeGroupsStore, type GroupMemberReference } from '../../stores/nodeGroups'
import type { NodeTagPanelProps } from './types'
import type { NodeTagDraft } from './useNodeTagDraft'
import { trackPendingRelation } from './useObservationRelationSave'

/** Saves only the wizard's submitted values and merges its responses into the overview. */
export function useObservationWizard(
  props: Readonly<NodeTagPanelProps>,
  draft: NodeTagDraft,
  observationMembers: Readonly<Ref<GroupMemberReference[]>>,
  saveCreation: (rows: AspectRow[]) => void,
) {
  const nodeGroups = useNodeGroupsStore()
  const step = ref<ObservationWizardStep>(null)
  const saving = ref(false)
  const saveFailed = ref(false)
  const busy = computed(() => saving.value || !!props.creation?.saving)

  watch([() => props.visible, () => props.node, () => props.relation?.id, () => !!props.creation], () => {
    step.value = null
  })
  watch(step, value => {
    if (!value) saveFailed.value = false
  })

  async function submit(row: AspectRow): Promise<void> {
    if (busy.value) return
    if (props.creation) {
      saveCreation([row])
      return
    }
    if (!props.relation || props.node) return

    const pendingIds = draft.pendingRelationIds.value
    const members = observationMembers.value
    saving.value = true
    saveFailed.value = false
    try {
      for (const tag of crossSectionTags([row])) {
        const index = draft.aspectRows.value.findIndex(entry => entry.relationId !== undefined && entry.originAspect !== undefined
          && entry.approvedKeys.length === 0 && aspectTagKey(entry, entry.originAspect) === tag.key)
        const id = draft.aspectRows.value[index]?.relationId
        const saved = await nodeGroups.save(id === undefined ? { members, tags: [tag] } : { id, tags: [tag] })
        if (!props.visible || pendingIds !== draft.pendingRelationIds.value) return
        if (!saved) {
          saveFailed.value = true
          return
        }

        // Apply each completed write immediately so the wizard can retry without creating it again.
        const updated = splitRelationRangeDraft([saved])
        draft.rows.value.push(...updated.rows)
        if (index === -1) {
          draft.aspectRows.value.push(...updated.aspectRows)
        } else {
          draft.aspectRows.value.splice(index, 1, ...updated.aspectRows)
        }
        trackPendingRelation(pendingIds, saved)
      }
      step.value = null
    } finally {
      saving.value = false
    }
  }

  return { step, busy, saveFailed, submit }
}
