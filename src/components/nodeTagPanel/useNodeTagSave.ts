import { ref, type Ref } from 'vue'
import type { AspectRow } from '../../lib/crossSection'
import { buildTranslationProposals } from '../../lib/tagDrafts'
import type { NodeCreationInput } from '../../map/nodeCreation'
import type { GroupMemberReference, NodeGroup } from '../../stores/nodeGroups'
import { useSettingsStore } from '../../stores/settings'
import { useUserNodesStore } from '../../stores/userNodes'
import type { NodeTagPanelProps } from './types'
import type { NodeTagDraft } from './useNodeTagDraft'
import { useObservationRelationSave } from './useObservationRelationSave'

interface SaveHandlers {
  create(input: NodeCreationInput): void
  savedRelation(relation: NodeGroup): void
  close(): void
}

/** Coordinates the drawer's overview Save action and hands creation payloads to the map. */
export function useNodeTagSave(
  props: Readonly<NodeTagPanelProps>,
  draft: NodeTagDraft,
  observationMembers: Readonly<Ref<GroupMemberReference[]>>,
  handlers: SaveHandlers,
) {
  const userNodes = useUserNodesStore()
  const settings = useSettingsStore()
  const saveObservationRelations = useObservationRelationSave()
  const saving = ref(false)

  function saveCreation(crossSection: AspectRow[]): void {
    const locale = settings.locale
    handlers.create({
      tags: draft.observationRows.value.map(({ key, value }) => ({ key: key.trim(), value })),
      translationLocale: locale,
      translations: draft.observationRows.value.flatMap(row => buildTranslationProposals(row, locale)),
      name: '',
      crossSection,
    })
  }

  async function save(): Promise<void> {
    const { node, relation, creation } = props
    if (saving.value || creation?.saving) return
    if ((!node && !creation && !relation) || draft.hasIncompleteTags.value) {
      draft.saveAttempted.value = true
      return
    }
    if (creation) {
      saveCreation(draft.aspectRows.value)
      return
    }

    // Each loaded draft has its own pending ID set. A late response must leave another selection alone.
    const pendingIds = draft.pendingRelationIds.value
    const isCurrentDraft = () => props.visible && pendingIds === draft.pendingRelationIds.value
    const observationRows = draft.observationRows.value
    const aspectRows = draft.aspectRows.value
    const locale = settings.locale
    saving.value = true
    try {
      const nodeRows = observationRows.filter(row => row.persistedOnNode)
      // Names remain node metadata. Complete that write before resolving members for new relations.
      if (node && nodeRows.length > 0) {
        const { provider, providerNodeId, latitude, longitude } = node
        const saved = await userNodes.save({
          provider, providerNodeId, latitude, longitude,
          tags: [...draft.rows.value, ...nodeRows].map(({ key, value }) => ({ key: key.trim(), value })),
          translationLocale: locale,
          translations: nodeRows.flatMap(row => buildTranslationProposals(row, locale)),
        })
        if (!saved || !isCurrentDraft()) return
      }

      const saved = await saveObservationRelations({
        observationRows, aspectRows, pendingIds, members: observationMembers.value, locale,
      })
      if (!saved || !isCurrentDraft()) return

      // A completed node save ends the editing session, so the drawer closes
      // (it reloads a fresh draft from the stores the next time it opens). If
      // the selected relation was removed, continue editing another relation
      // on the range, or close the drawer when the range is empty.
      if (node) {
        handlers.close()
      } else if (relation) {
        const onRange = draft.relationsOnRange(relation)
        const target = onRange.find(group => group.id === relation.id) ?? onRange[0]
        if (target) {
          draft.loadRelationDraft(target)
          handlers.savedRelation(target)
        } else {
          handlers.close()
        }
      }
    } finally {
      saving.value = false
    }
  }

  return { save, saveCreation, saving }
}
