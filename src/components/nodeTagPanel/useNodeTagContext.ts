import { computed, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNodeGroupsStore, type GroupMemberReference } from '../../stores/nodeGroups'
import { useOsmDataStore } from '../../stores/osmData'
import { nodeKey, tagValue, useUserNodesStore, type RelatedNode, type TagEntry } from '../../stores/userNodes'
import type { NodeTagPanelProps } from './types'

export interface RelationParentTags {
  key: string
  name: string
  osmTagEntries: TagEntry[]
  customTags: TagEntry[]
}

const tagEntries = (tags: Record<string, string> = {}): TagEntry[] =>
  Object.entries(tags).map(([key, value]) => ({ key, value }))

/** Resolves the current selection and its read-only context from the map stores. */
export function useNodeTagContext(props: Readonly<NodeTagPanelProps>) {
  const { t } = useI18n()
  const userNodes = useUserNodesStore()
  const nodeGroups = useNodeGroupsStore()
  const osmData = useOsmDataStore()

  const isRelation = computed(() => !props.creation && !!props.relation && !props.node)
  const savedNode = computed(() => props.node ? userNodes.byIdentity.get(nodeKey(props.node)) : undefined)
  const nodeRelations = computed(() => props.node ? nodeGroups.byMember.get(nodeKey(props.node)) ?? [] : [])
  const osmTagEntries = computed(() => tagEntries(props.node?.osmTags))
  const namedMembers = computed(() => (props.relation?.members ?? []).filter(member => !!member.name?.trim()))

  function osmTagsFor(node: Pick<RelatedNode, 'provider' | 'providerNodeId'>) {
    return node.provider === 'OSM' ? osmData.tagsById?.get(node.providerNodeId) : undefined
  }

  const memberParents = computed(() => props.relation?.members
    .flatMap(member => userNodes.byIdentity.get(nodeKey(member))?.parents ?? []) ?? [])

  // Explicit parent summaries can include parents whose members are absent from the node cache.
  const relationParents = computed(() => [...new Map(
    (props.relation?.parents ?? memberParents.value).map(parent => [nodeKey(parent), parent]),
  ).values()])

  watch([() => props.visible, isRelation, () => props.relation], ([visible, editingRelation, relation]) => {
    if (visible && editingRelation && (relation?.parents?.some(parent => parent.provider === 'OSM')
      || memberParents.value.some(parent => parent.provider === 'OSM'))) {
      void osmData.load()
    }
  }, { immediate: true })

  function relationParentName(parent: RelatedNode): string | undefined {
    const saved = userNodes.byIdentity.get(nodeKey(parent))
    return tagValue(saved?.tags, 'name')?.trim() || parent.name?.trim() || osmTagsFor(parent)?.name?.trim()
  }

  const relationParentTagGroups = computed((): RelationParentTags[] => relationParents.value.map(parent => ({
    key: nodeKey(parent),
    name: relationParentName(parent) ?? parent.providerNodeId,
    osmTagEntries: tagEntries(osmTagsFor(parent)),
    customTags: userNodes.byIdentity.get(nodeKey(parent))?.tags ?? parent.tags,
  })).filter(group => group.osmTagEntries.length > 0 || group.customTags.length > 0))

  const headerLabel = computed(() => {
    if (props.creation) {
      return props.creation.parentNames.filter(Boolean).join(', ').trim() || t('map.create.add')
    }
    if (isRelation.value) {
      const parentNames = [...new Set(relationParents.value.map(relationParentName))].join(', ').trim()
      const name = props.relation?.name?.trim()
      return [parentNames, name].filter(Boolean).join(' > ') || t('relationEditor.title')
    }
    const parent = savedNode.value?.parents[0]
    const parentName = parent && (parent.name?.trim() || osmTagsFor(parent)?.name?.trim())
    const name = tagValue(savedNode.value?.tags, 'name')?.trim() || (props.node && osmTagsFor(props.node)?.name?.trim())
    return [parentName, name].filter(Boolean).join(' > ') || t('nodeEditor.title')
  })

  // New observations share the relation's ordered range or use the selected node as their only member.
  const observationMembers = computed((): GroupMemberReference[] => {
    if (isRelation.value && props.relation) {
      return props.relation.members.map(member => ({ id: member.id }))
    }
    if (savedNode.value) {
      return [{ id: savedNode.value.id }]
    }
    if (props.node) {
      const { providerNodeId, latitude, longitude } = props.node
      return [{ providerNodeId, latitude, longitude }]
    }
    return []
  })

  return { isRelation, nodeRelations, osmTagEntries, namedMembers, relationParentTagGroups, headerLabel, observationMembers }
}
