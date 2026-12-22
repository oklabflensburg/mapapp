import { computed, ref, watch, type Ref } from 'vue'
import type { AspectRow } from '../../lib/crossSection'
import { splitNodeDraft, splitNodeObservationRelations, splitRelationRangeDraft, type TagRow } from '../../lib/tagDrafts'
import { useNodeGroupsStore, type NodeGroup } from '../../stores/nodeGroups'
import { nodeKey, useUserNodesStore, type NodeEditTarget } from '../../stores/userNodes'
import type { NodeTagPanelProps } from './types'

/** Owns the editable rows, validation, and the lifetime of a selection's draft. */
export function useNodeTagDraft(props: Readonly<NodeTagPanelProps>, nodeRelations: Readonly<Ref<NodeGroup[]>>) {
  const userNodes = useUserNodesStore()
  const nodeGroups = useNodeGroupsStore()
  const rows = ref<TagRow[]>([])
  const observationRows = ref<TagRow[]>([])
  const aspectRows = ref<AspectRow[]>([])
  // Each draft tracks its pending relations so removing a row can delete the corresponding relation.
  const pendingRelationIds = ref(new Set<number>())
  const saveAttempted = ref(false)

  const hasIncompleteTags = computed(() => [...rows.value, ...observationRows.value]
    .some(row => !row.key.trim() || !row.value.trim())
    || ((props.creation ? props.creation.count > 1 : !!props.relation && !props.node)
      && aspectRows.value.some(row => !Object.values(row.values).some(value => value))))

  // Parallel observations belong to the same draft when their ordered member IDs match.
  function relationsOnRange(relation: NodeGroup): NodeGroup[] {
    const fresh = nodeGroups.groups.find(group => group.id === relation.id) ?? relation
    if (fresh.members.length === 0) {
      return [fresh]
    }
    return nodeGroups.groups.filter(group => group.members.length === fresh.members.length
      && group.members.every((member, index) => member.id === fresh.members[index].id))
  }

  function loadRelationDraft(relation: NodeGroup): void {
    const onRange = relationsOnRange(relation)
    const draft = splitRelationRangeDraft(onRange)
    rows.value = draft.rows
    observationRows.value = draft.observationRows
    aspectRows.value = draft.aspectRows
    pendingRelationIds.value = new Set(onRange.filter(group => group.observations.length > 0).map(group => group.id))
  }

  function loadNodeDraft(node: NodeEditTarget): void {
    const existing = userNodes.byIdentity.get(nodeKey(node))
    const metadata = existing ? splitNodeDraft(existing) : { rows: [], observationRows: [] }
    const pending = nodeRelations.value.filter(group => group.members.length === 1 && group.observations.length > 0)
    const observed = splitNodeObservationRelations(pending)

    // Pending node metadata shares the observation form but saves on the node.
    rows.value = metadata.rows
    observationRows.value = [...metadata.observationRows, ...observed.observationRows]
    aspectRows.value = observed.aspectRows
    pendingRelationIds.value = new Set(pending.map(group => group.id))
  }

  // Watch creation mode as a boolean so placement counts and save progress preserve the input.
  // When the panel opens, the relations refresh first: the store loads only on
  // map mount and login, so an approval that happened since would otherwise
  // leave a frozen observation looking pending — an editable row whose save
  // then fails with "Approved observations are read-only".
  watch([() => props.visible, () => props.node, () => props.relation, () => !!props.creation],
    async ([visible, node, relation, creating], [wasVisible]) => {
      saveAttempted.value = false
      if (!visible) return
      if (!wasVisible) {
        await nodeGroups.load()
        // The selection may have changed or the panel closed while loading;
        // the newer watcher invocation then builds the draft.
        if (!props.visible || props.node !== node || props.relation !== relation || !!props.creation !== creating) return
      }
      if (creating) {
        rows.value = []
        observationRows.value = []
        aspectRows.value = []
        pendingRelationIds.value = new Set()
      } else if (node) {
        loadNodeDraft(node)
      } else if (relation) {
        loadRelationDraft(relation)
      }
    }, { immediate: true })

  return { rows, observationRows, aspectRows, pendingRelationIds, saveAttempted, hasIncompleteTags, relationsOnRange, loadRelationDraft, loadNodeDraft }
}

export type NodeTagDraft = ReturnType<typeof useNodeTagDraft>
