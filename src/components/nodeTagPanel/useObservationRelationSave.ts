import { aspectTagKey, type AspectRow } from '../../lib/crossSection'
import { buildTranslationProposals, type TagRow } from '../../lib/tagDrafts'
import { useNodeGroupsStore, type GroupMemberReference, type NodeGroup } from '../../stores/nodeGroups'

interface ObservationRelationDraft {
  observationRows: TagRow[]
  aspectRows: AspectRow[]
  pendingIds: Set<number>
  members: GroupMemberReference[]
  locale: 'en' | 'de'
}

/** Keeps the set of deletable pending relations in sync with a successful write. */
export function trackPendingRelation(pendingIds: Set<number>, saved: NodeGroup): void {
  if (saved.observations.length > 0) {
    pendingIds.add(saved.id)
  } else {
    pendingIds.delete(saved.id)
  }
}

/** Persists the overview's observation rows, one tag per relation. */
export function useObservationRelationSave() {
  const nodeGroups = useNodeGroupsStore()
  // An aspect row may create several relations. Store each returned ID so a retry updates it.
  const aspectRelationIds = new WeakMap<AspectRow, Map<string, number>>()

  return async function saveObservationRelations({ observationRows, aspectRows, pendingIds, members, locale }: ObservationRelationDraft): Promise<boolean> {
    const retainedIds = new Set<number>()

    for (const row of observationRows) {
      if (row.persistedOnNode) continue
      const target = row.relationId === undefined ? { members } : { id: row.relationId }
      const saved = await nodeGroups.save({
        ...target,
        tags: [{ key: row.key.trim(), value: row.value }],
        translationLocale: locale,
        translations: buildTranslationProposals(row, locale),
      })
      if (!saved) return false
      row.relationId = saved.id
      retainedIds.add(saved.id)
      trackPendingRelation(pendingIds, saved)
    }

    for (const row of aspectRows) {
      // A cleared value still belongs to its row. Removing the row removes the relation.
      if (row.relationId !== undefined) retainedIds.add(row.relationId)
      const ids = aspectRelationIds.get(row) ?? new Map<string, number>()
      for (const [aspect, value] of Object.entries(row.values)) {
        if (!value || row.approvedKeys.includes(aspect)) continue
        const originalId = aspect === row.originAspect ? row.relationId : undefined
        const id = originalId ?? ids.get(aspect)
        const saved = await nodeGroups.save({
          ...(id === undefined ? { members } : { id }),
          tags: [{ key: aspectTagKey(row, aspect), value }],
        })
        if (!saved) return false
        if (id === undefined) {
          ids.set(aspect, saved.id)
          aspectRelationIds.set(row, ids)
        }
        retainedIds.add(saved.id)
        trackPendingRelation(pendingIds, saved)
      }
    }

    // A missing row means delete only after every write succeeded. This preserves rows whose saves failed.
    for (const id of pendingIds) {
      if (retainedIds.has(id)) continue
      if (!await nodeGroups.remove(id)) return false
      pendingIds.delete(id)
    }
    return true
  }
}
