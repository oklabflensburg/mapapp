<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import * as L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import { useUserNodesStore } from '../stores/userNodes'
import { nodeKey, tagValue, type NodeEditTarget, type SaveUserNodeInput, type TagEntry, type UserNode } from '../stores/userNodes'
import { useNodeGroupsStore, type NodeGroup } from '../stores/nodeGroups'
import { useAuthStore } from '../stores/auth'
import '../map/leafletIcons'
import {
  DEFAULT_CENTER,
  DEFAULT_ZOOM,
  FOCUS_ZOOM,
  MAP_BOUNDS,
  MAP_MAX_ZOOM,
  MOVE_RENDER_DEBOUNCE_MS,
  OSM_TILE_URL,
  OSM_TILE_MAX_ZOOM,
  OSM_TILE_ATTRIBUTION,
} from '../map/mapConfig'
import { useOsmDataStore } from '../stores/osmData'
import { OsmFeatureLayer } from '../map/osmFeatureLayer'
import { UserNodeLayer } from '../map/userNodeLayer'
import { NodeGroupLayer } from '../map/nodeGroupLayer'
import { PendingNodeLayer } from '../map/pendingNodeLayer'
import type { NodeCreationInput } from '../map/nodeCreation'
import { crossSectionTags } from '../lib/crossSection'
import { orderByWayDirection } from '../lib/parentDirection'
import { chainStreetWays } from '../lib/wayChain'
import { RoutingLayer } from '../map/routingLayer'
import { useRoutingStore } from '../stores/routing'
import { useSettingsStore } from '../stores/settings'
import { useTagKeyLabelsStore } from '../stores/tagKeyLabels'
import { locateUser, type LocationLayers, type MapStatus } from '../map/geolocation'

// When set, the map starts centered on this position instead of the default
// Flensburg view. The view stays locked to the Flensburg area either way.
const props = defineProps<{
  previewCenter?: { latitude: number; longitude: number; zoom?: number }
  // Admin review preview (see HomeView): when set, only this pending
  // observation relation is drawn — other pending relations stay hidden so
  // overlapping pending observations cannot cover the reviewed one. Approved
  // relations keep rendering; the reviewed relation draws last, on top.
  reviewNodeGroupId?: number
}>()

const emit = defineEmits<{
  (event: 'status', status: MapStatus): void
  (event: 'edit-node', node: NodeEditTarget): void
  (event: 'deselect-node'): void
  (event: 'edit-relation', group: NodeGroup): void
  (event: 'deselect-relation'): void
}>()

const container = ref<HTMLDivElement>()
const { t, locale } = useI18n()
const auth = useAuthStore()
const routing = useRoutingStore()
const settings = useSettingsStore()
const tagKeyLabels = useTagKeyLabelsStore()
const createMode = ref(false)
const creating = ref(false)
const createFailed = ref(false)
// A placement was rejected because its parent way does not share the
// batch's street direction; the message stays until the next accepted
// placement or a finished/aborted batch (see placementChainsWithBatch).
const parentConflict = ref(false)
// Creation runs in two steps: nodes are drawn first, and the observation
// panel only opens once the drawn batch is accepted.
const batchAccepted = ref(false)

// A node placed in edit mode keeps its own parent reference until Save
// commits the batch.
interface PendingNode {
  providerNodeId: string
  latitude: number
  longitude: number
  parent?: SaveUserNodeInput['parent']
  // Identity key of the parent this placement belongs to, so the batch's
  // shared parent survives until the relation is composed.
  parentKey?: string
}

// Keep placed nodes and partial saves on the map; the shared editor owns
// the name and observation drafts until the batch is submitted.
const pendingNodes = ref<PendingNode[]>([])
const savedBatchNodes = ref<UserNode[]>([])
const savedBatchObservations = new Map<string, number>()
// The panel opens only once the drawn batch is accepted: toggling add mode
// alone keeps the map clear for picking the section.
const creation = computed(() => createMode.value
  && pendingNodes.value.length + savedBatchNodes.value.length > 0 ? {
    count: pendingNodes.value.length + savedBatchNodes.value.length,
    parentNames: [...new Set(Object.values(placedParents.value))],
    saving: creating.value,
    failed: createFailed.value,
    accepted: batchAccepted.value,
  } : null)
// Keep parent labels through partial saves and retries.
const placedParents = ref<Record<string, string>>({})

let map: L.Map | undefined
let locationLayers: LocationLayers = {}

// The selected node's provider id; null while nothing is selected. The node
// panel stays open as long as an element is selected.
let selectedProviderNodeId: string | undefined

// The selected relation's id; its area is highlighted while the relation
// panel is open. Reactive so re-renders pick up the highlight.
const selectedGroupId = ref<number | undefined>(undefined)

// Set when a click hit a rendered feature; Leaflet fires the feature's click
// handlers before the map-level click, so the map handler can tell feature
// clicks and clicks on empty space apart.
let clickOnFeature = false

function clearSelection(): void {
  selectedProviderNodeId = undefined
  selectedGroupId.value = undefined
  osmFeatureLayer?.clearSelection()
}

// Margin kept between a focused element and the edges of the map strip that
// stays visible above the editor drawer.
const FOCUS_MARGIN_PX = 32
// Fallback for the drawer height before DrawerResizeHandle applied the
// stored choice; mirrors the 75dvh default of the panel styles.
const DEFAULT_DRAWER_DVH = 75

// Height of the editor drawer in pixels: it covers the bottom of the
// viewport, so only the strip above it shows the map. DrawerResizeHandle
// persists the drawer height as a dvh custom property on <html>.
function drawerHeight(): number {
  const dvh = Number.parseFloat(
    document.documentElement.style.getPropertyValue('--map-editor-height'),
  )
  return Number.isFinite(dvh) ? (dvh / 100) * window.innerHeight : (DEFAULT_DRAWER_DVH / 100) * window.innerHeight
}

// Opening the observation panel covers most of the map: the selection pans
// into the strip that stays visible above the drawer. The zoom level never
// changes — the element is centered in the strip instead of fitted to it. An
// element already inside the strip is left alone, so browsing with an open
// panel does not re-center on every tap.
function focusSelection(points: { latitude: number; longitude: number }[]): void {
  const mapInstance = map
  if (mapInstance === undefined || points.length === 0) {
    return
  }
  const size = mapInstance.getSize()
  const stripBottom = Math.max(size.y - drawerHeight(), FOCUS_MARGIN_PX)
  const bounds = L.latLngBounds(points.map((point) => [point.latitude, point.longitude]))
  const northEast = mapInstance.latLngToContainerPoint(bounds.getNorthEast())
  const southWest = mapInstance.latLngToContainerPoint(bounds.getSouthWest())
  if (
    northEast.y >= FOCUS_MARGIN_PX &&
    southWest.y <= stripBottom - FOCUS_MARGIN_PX &&
    northEast.x <= size.x - FOCUS_MARGIN_PX &&
    southWest.x >= FOCUS_MARGIN_PX
  ) {
    return
  }
  const center = L.point((northEast.x + southWest.x) / 2, (northEast.y + southWest.y) / 2)
  mapInstance.panBy(L.point(center.x - size.x / 2, center.y - stripBottom / 2), { animate: true })
}

// Selects a relation: its whole area is highlighted and any node highlight
// is dropped. Exposed so the view highlights a relation that was opened from
// the node panel.
function selectRelation(group: NodeGroup): void {
  clearSelection()
  selectedGroupId.value = group.id
  focusSelection(group.members)
}

// A click on a relation's line selects the relation itself; tags
// edited then apply to the whole street part, not to a single node.
function onSelectGroup(group: NodeGroup): void {
  clickOnFeature = true
  selectRelation(group)
  emit('edit-relation', group)
}

function onEditNode(target: NodeEditTarget, click: L.LatLng): boolean {
  clickOnFeature = true
  if (routing.mode) {
    // Routing points are plain positions; feature selection is suppressed.
    routing.setPoint({ latitude: click.lat, longitude: click.lng })
    return false
  }
  if (createMode.value || creating.value) {
    // Clicks only place pending nodes; saving happens in the dialog.
    if (!creating.value) placePendingNode(click, target)
    return false
  }
  // The selection moved to another element; drop the previous highlight.
  clearSelection()
  selectedProviderNodeId = nodeKey(target)
  emit('edit-node', target)
  focusSelection([target])
  return true
}

// Entering one map mode always leaves the other: edit mode places nodes,
// routing mode places route points, and both interpret map clicks.
function toggleCreateMode(): void {
  if (creating.value) return
  // Leaving edit mode discards placed but unsaved nodes.
  clearPendingNodes()
  createMode.value = !createMode.value
  if (createMode.value) {
    routing.exit()
    clearSelection()
    emit('deselect-node')
    emit('deselect-relation')
  }
}

function toggleRoutingMode(): void {
  if (routing.mode) {
    routing.exit()
    return
  }
  createMode.value = false
  clearPendingNodes()
  clearSelection()
  emit('deselect-node')
  emit('deselect-relation')
  routing.enter()
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    if (createMode.value && !creating.value) toggleCreateMode()
    else if (routing.mode) routing.exit()
  }
}

// Each placement belongs to the feature it hits. Selecting a child uses its
// existing parent, matching the backend's one-level parent/child model.
function placePendingNode(click: L.LatLng, target?: NodeEditTarget): void {
  const existing = target ? userNodes.byIdentity.get(nodeKey(target)) : undefined
  const parent = existing?.parents[0] ?? existing ?? target
  const parentKeyValue = parent ? nodeKey(parent) : undefined
  // A drawn section lies on one street: a placement whose parent way has a
  // different direction than the ways already placed is rejected (see
  // placementChainsWithBatch) instead of creating a directionless relation.
  if (!placementChainsWithBatch(parentKeyValue)) {
    parentConflict.value = true
    return
  }
  parentConflict.value = false
  if (parent) {
    placedParents.value[nodeKey(parent)] = ('name' in parent ? parent.name : undefined)
      || ('tags' in parent ? tagValue(parent.tags, 'name') : undefined)
      || (parent.provider === 'OSM' ? osmData.tagsById?.get(parent.providerNodeId)?.name : undefined)
      || parent.providerNodeId
  }
  const node: PendingNode = {
    providerNodeId: crypto.randomUUID(),
    latitude: click.lat,
    longitude: click.lng,
    parentKey: parentKeyValue,
    parent: parent
      ? parent.id !== undefined
        ? { id: parent.id }
        : { providerNodeId: parent.providerNodeId, latitude: target!.latitude, longitude: target!.longitude }
      : undefined,
  }
  pendingNodes.value = [...pendingNodes.value, node]
  pendingNodeLayer?.render(pendingNodes.value)
}

// Whether a placement with the given parent still chains with the parent
// ways already in the batch: the batch's OSM way parents must join into one
// continuous street line (see chainStreetWays). False exactly when the
// placement would add a second way of a different direction — another
// street, or ways that do not connect into one line. Parents without a
// direction (no parent, an OSM point node, a local node) never conflict.
function placementChainsWithBatch(parentKeyValue: string | undefined): boolean {
  const keys = new Set<string | undefined>([parentKeyValue])
  for (const node of [...savedBatchNodes.value, ...pendingNodes.value]) {
    keys.add(nodeParentKey(node))
  }
  if (countWayParents(keys) < 2) {
    return true
  }
  return streetLineFor(keys) !== null
}

// The continuous parent street line over the given parent identity keys
// (see nodeKey): the OSM way parents joined into one line — directly at
// shared endpoints, or through the street's own intermediate sections at
// crossroads the editor placed no node on (see chainStreetWays) — or null
// when they do not form one street. The ways are ordered by their ids
// before chaining, so the line — and with it the inherited direction — is
// the same whatever order the nodes were placed in.
function streetLineFor(keys: Iterable<string | undefined>): [number, number][] | null {
  const wayIds = [...keys]
    .filter((key): key is string =>
      key !== undefined && key.startsWith('OSM:')
      && osmData.lineStringById.has(key.slice('OSM:'.length)))
    .map(key => key.slice('OSM:'.length))
  if (wayIds.length === 0) {
    return null
  }
  return chainStreetWays({
    parentIds: wayIds,
    geometryOf: id => osmData.lineStringById.get(id),
    nameOf: id => osmData.tagsById?.get(id)?.name ?? null,
    waysAt: endpoint => osmData.lineWaysByEndpoint.get(`${endpoint[0]},${endpoint[1]}`) ?? [],
  }) ?? null
}

// How many of the keys are OSM way parents.
function countWayParents(keys: Iterable<string | undefined>): number {
  let count = 0
  for (const key of keys) {
    if (key !== undefined && key.startsWith('OSM:')
      && osmData.lineStringById.has(key.slice('OSM:'.length))) {
      count += 1
    }
  }
  return count
}

// The dialog name overrides any name tag on the node or relation; the other
// tag entries pass through unchanged.
function withNameTag(tags: TagEntry[] | undefined, name: string): TagEntry[] {
  const others = (tags ?? []).filter((tag) => tag.key !== 'name')
  return name !== '' ? [...others, { key: 'name', value: name }] : others
}

// Commits the batch: every pending node is saved, then every drafted
// observation becomes its own node relation over the placed range —
// one observation = one relation (see specs/map-editing/observation-relations/
// spec.md). A single placed node stays a plain node when it carries nothing
// (the dialog name becomes its name tag). Saved nodes are kept on failure,
// so a retry never saves a node twice.
async function savePendingNodes(input: NodeCreationInput): Promise<void> {
  if (creating.value) return
  if (pendingNodes.value.length === 0 && savedBatchNodes.value.length === 0) return
  creating.value = true
  createFailed.value = false
  try {
    // One observation relation per drafted tag: plain observation rows plus
    // one per composer aspect value. Translation proposals travel with the
    // plain observation rows they belong to.
    const observationTags: { tag: TagEntry; translations: NodeCreationInput['translations'] }[] = input.tags.map(tag => ({
      tag,
      translations: input.translations?.find(proposal => proposal.key === tag.key && proposal.value === tag.value)
        ? [input.translations.find(proposal => proposal.key === tag.key && proposal.value === tag.value)!]
        : [],
    }))
    for (const tag of crossSectionTags(input.crossSection)) {
      observationTags.push({ tag, translations: [] })
    }
    const name = input.name.trim()
    const isSingle = pendingNodes.value.length + savedBatchNodes.value.length === 1

    while (pendingNodes.value.length > 0) {
      const node = pendingNodes.value[0]
      // A lone node keeps its name as node metadata (a name tag) whether or
      // not observations were drafted: the observations save as their own
      // relations anchored on this node.
      const tags = isSingle && name !== '' ? withNameTag([], name) : []
      const saved = await userNodes.save({
        provider: 'local',
        providerNodeId: node.providerNodeId,
        latitude: node.latitude,
        longitude: node.longitude,
        tags,
        ...(isSingle ? { translationLocale: input.translationLocale, translations: input.translations } : {}),
        ...(node.parent ? { parent: node.parent } : {}),
      })
      if (!saved) {
        createFailed.value = true
        return
      }
      pendingNodes.value = pendingNodes.value.slice(1)
      pendingNodeLayer?.render(pendingNodes.value)
      savedBatchNodes.value = [...savedBatchNodes.value, saved]
    }

    if (isSingle && observationTags.length === 0) {
      const saved = savedBatchNodes.value[0]
      finishBatch()
      createMode.value = false
      clearSelection()
      selectedProviderNodeId = nodeKey(saved)
      emit('edit-node', { ...saved, osmTags: {} })
      return
    }

    // Corrected direction first: members listed along the parent street
    // when its direction applies, placement order otherwise.
    const way = batchStreetLine.value
    const orderedSaved = way === null ? savedBatchNodes.value : orderByWayDirection(savedBatchNodes.value, way)
    const memberReferences = orderedSaved.map((node) => ({ id: node.id }))

    let firstSavedGroup: NodeGroup | null = null
    for (const { tag, translations } of observationTags) {
      const id = savedBatchObservations.get(tag.key)
      const group = await nodeGroups.save({
        ...(id === undefined ? {} : { id }),
        members: memberReferences,
        tags: [tag],
        ...(input.translationLocale ? { translationLocale: input.translationLocale } : {}),
        ...(translations ? { translations } : {}),
        ...(!isSingle && name !== '' ? { name } : {}),
      })
      if (!group) {
        createFailed.value = true
        return
      }
      savedBatchObservations.set(tag.key, group.id)
      firstSavedGroup ??= group
    }

    // A range without observations still becomes its relation: the placed
    // nodes stay connected as a street part, and the relation editor that
    // opens afterwards collects the observations (a drafted name stays the
    // relation's metadata).
    if (observationTags.length === 0 && savedBatchObservations.size === 0) {
      const group = await nodeGroups.save({
        members: memberReferences,
        ...(name !== '' ? { name } : {}),
      })
      if (!group) {
        createFailed.value = true
        return
      }
      firstSavedGroup = group
    }

    const anchorGroup = firstSavedGroup
      ?? [...nodeGroups.groups].find(group => orderedSaved.some((node) => group.members.some((member) => member.id === node.id)))
      ?? null
    const singleSaved = savedBatchNodes.value[0]
    finishBatch()
    createMode.value = false
    clearSelection()
    if (isSingle && singleSaved) {
      // A single placed point stays the edited element: its observations
      // anchor on the node, so the node editor opens.
      selectedProviderNodeId = nodeKey(singleSaved)
      emit('edit-node', { ...singleSaved, osmTags: {} })
    } else if (anchorGroup) {
      emit('edit-relation', anchorGroup)
    }
  } finally {
    creating.value = false
  }
}

// Accepting the drawn batch opens the observation panel: the placed range
// moves into the map strip that stays visible above it.
function acceptBatch(): void {
  batchAccepted.value = true
  focusSelection(relationPreviewPoints.value)
}

function finishBatch(): void {
  pendingNodes.value = []
  savedBatchNodes.value = []
  savedBatchObservations.clear()
  placedParents.value = {}
  createFailed.value = false
  parentConflict.value = false
  batchAccepted.value = false
  pendingNodeLayer?.render([])
}

function clearPendingNodes(): void {
  finishBatch()
}

// Abort discards every placed but unsaved node and leaves edit mode.
function abortCreation(): void {
  if (creating.value) return
  finishBatch()
  createMode.value = false
}

// Re-requests the position and moves the view onto it; locateUser replaces
// the previous marker and accuracy circle.
function locateSelf(): void {
  locationLayers = locateUser(() => map, (status) => emit('status', status), locationLayers)
}

// Exposed so the view can drop the map highlight when a panel closes, and
// highlight a relation opened from the node panel.
defineExpose({ clearSelection, selectRelation, creation, savePendingNodes, abortCreation })

// User nodes (saved edits) rendered on top of the OSM layer.
const userNodes = useUserNodesStore()
const nodeGroups = useNodeGroupsStore()
const osmData = useOsmDataStore()

// Local nodes remain selectable after approval. The API returns approved
// nodes plus the current user's pending nodes. OSM overlays keep markers
// only for pending observations or nodes awaiting their first tags.
const visibleUserNodes = computed(() =>
  userNodes.nodes.filter((node) =>
    node.provider === 'local' ||
    node.observations.length > 0 || node.tags.length === 0))

// "1.2 km · 14 min walk" style summary of the found route.
const routeSummary = computed(() => {
  const route = routing.route
  if (!route) return ''
  const distance = route.distance < 1000
    ? `${Math.round(route.distance)} m`
    : `${new Intl.NumberFormat(locale.value, { maximumFractionDigits: 1 }).format(route.distance / 1000)} km`
  return t('map.routing.summary', {
    distance,
    minutes: Math.max(1, Math.round(route.time / 60)),
  })
})

// Way parts the route crosses although the user's avoid rating wanted to
// keep them out of it (the backend sends one warning per crossed
// preference, see RoutingController); the route found no reasonable
// alternative. Labels resolve like the profile page's preference rows,
// with the selected value appended when one exists.
const routeWarnings = computed(() => {
  const route = routing.route
  if (!route?.warnings?.length) return []
  return route.warnings.map((warning) => {
    const label = tagKeyLabels.labels[warning.tag] ?? settings.preferenceLabels[warning.tag] ?? tagKeyLabels.label(warning.tag)
    const value = settings.preferenceValues[warning.tag]
    const valueLabel = value
      ? settings.preferenceValueOptions[warning.tag]?.find((option) => option.value === value)?.label
      : undefined
    return valueLabel ? `${label} ${valueLabel}` : label
  })
})

let osmFeatureLayer: OsmFeatureLayer | undefined
let nodeGroupLayer: NodeGroupLayer | undefined
let userNodeLayer: UserNodeLayer | undefined
let pendingNodeLayer: PendingNodeLayer | undefined
let routingLayer: RoutingLayer | undefined
let renderTimer: ReturnType<typeof setTimeout> | undefined

// Relation lines are clickable only while browsing: in the create and
// routing modes their clicks must reach the nodes and features beneath.
const areasInteractive = computed(
  () =>
    !routing.mode &&
    !createMode.value &&
    !creating.value,
)

// The identity key of the parent a placed or saved batch node belongs to.
function nodeParentKey(node: PendingNode | UserNode): string | undefined {
  if ('parentKey' in node && node.parentKey !== undefined) {
    return node.parentKey
  }
  const parents = (node as UserNode).parents
  return parents?.[0] ? nodeKey(parents[0]) : undefined
}

// The batch's distinct parent identity keys (see nodeKey): one entry per
// different parent among the placed nodes, undefined for a parentless
// node. Null outside the active batch.
const batchParentKeys = computed<(string | undefined)[] | null>(() => {
  if (!createMode.value && !creating.value) {
    return null
  }
  const batch = [...savedBatchNodes.value, ...pendingNodes.value]
  if (batch.length === 0) {
    return null
  }
  return [...new Set(batch.map(nodeParentKey))]
})

// The continuous parent street whose direction the new relation adopts: the
// batch's OSM way parents chained into one line — a single way, or a street
// regularly split into several OSM ways at intersections, joined at shared
// endpoints or through the street's own intermediate sections at crossroads
// the editor placed no node on (see streetLineFor). The relation inherits
// that street's direction (see specs/map-editing/relation-parent-direction/
// spec.md). Null when the parents are not all OSM ways, their geometry
// is missing, or they do not connect into one line: any other parent mix
// leaves direction to the placement order.
const batchStreetLine = computed<[number, number][] | null>(() => {
  const keys = batchParentKeys.value
  if (keys === null || keys.some(key => !key?.startsWith('OSM:'))) {
    return null
  }
  return streetLineFor(keys)
})

// Ordered batch nodes: along the parent street when its direction applies,
// placement order otherwise. Used for the preview and the create save.
const orderedBatchNodes = computed(() => {
  if (createMode.value || creating.value) {
    const batch = [...savedBatchNodes.value, ...pendingNodes.value]
    return batchStreetLine.value === null ? batch : orderByWayDirection(batch, batchStreetLine.value)
  }
  return []
})

// Live preview of the relation being formed: the pending (and already saved)
// batch nodes in edit mode, where two or more nodes become a node relation
// on save. NodeGroupLayer draws the dashed line through them as soon as a
// second node exists; when a parent street's direction applies, it shows
// arrowheads along that inherited direction.
const relationPreviewPoints = computed(() =>
  orderedBatchNodes.value.map((node) => ({ latitude: node.latitude, longitude: node.longitude })))

// The relations drawn on the map: everything, except in the admin review
// preview, where only the reviewed relation's pending line (plus approved
// relations) shows — drawn last, so nothing covers it.
const renderedNodeGroups = computed(() => {
  if (props.reviewNodeGroupId === undefined) {
    return nodeGroups.groups
  }
  const reviewed = nodeGroups.groups.find((group) => group.id === props.reviewNodeGroupId)
  return [...nodeGroups.groups.filter((group) => group.approved), ...(reviewed ? [reviewed] : [])]
})

function renderNodeGroups(): void {
  nodeGroupLayer?.render(renderedNodeGroups.value, relationPreviewPoints.value, {
    selectedGroupId: selectedGroupId.value,
    onSelect: areasInteractive.value ? onSelectGroup : undefined,
    previewShowsDirection: batchStreetLine.value !== null,
    // Relation lines follow their parent street's own geometry: the saved
    // relations chain their OSM way parents — through the street's
    // intermediate sections like the collected preview — into one line.
    streetLine: (providerNodeIds) => streetLineFor(providerNodeIds.map(id => `OSM:${id}`)) ?? undefined,
    ...(batchStreetLine.value !== null ? { previewWay: batchStreetLine.value } : {}),
  })
}

// Rebuilds the OSM layer first, then the node-group area lines after it, then
// the user-node markers, and the pending and routing layers last, so they are
// drawn (and hit-tested) in that order on the shared canvas renderer.
function renderLayers(): void {
  osmFeatureLayer?.render()
  renderNodeGroups()
  userNodeLayer?.render(visibleUserNodes.value)
  pendingNodeLayer?.render(pendingNodes.value)
  routingLayer?.render(routing.start, routing.end, routing.route)
}

function scheduleRenderLayers(): void {
  if (renderTimer) {
    clearTimeout(renderTimer)
  }
  renderTimer = setTimeout(renderLayers, MOVE_RENDER_DEBOUNCE_MS)
}

watch(
  () => renderedNodeGroups.value,
  () => renderNodeGroups(),
)

watch(
  relationPreviewPoints,
  () => renderNodeGroups(),
)

watch(
  [selectedGroupId, areasInteractive],
  () => renderNodeGroups(),
)

watch(
  () => visibleUserNodes.value,
  () => userNodeLayer?.render(visibleUserNodes.value),
)

watch(
  [() => routing.start, () => routing.end, () => routing.route],
  () => routingLayer?.render(routing.start, routing.end, routing.route),
)

// Logging in or out changes what the API returns: nodes and relations
// without approved content are only visible to their author, so the stores
// must be reloaded with the new session instead of keeping the previous
// user's data on the map.
watch(
  () => auth.user?.email,
  () => {
    void userNodes.load()
    void nodeGroups.load()
  },
)

async function loadOsmFeatures(): Promise<void> {
  const data = await osmData.load()
  if (!data) {
    return
  }
  osmFeatureLayer?.setFeatures(data.features)
  renderLayers()
}

onMounted(() => {
  if (!container.value) {
    return
  }

  // Canvas hit-testing is exact by default, so thin lines (e.g. 1.5px roads)
  // would need pixel-perfect clicks. tolerance widens the hit area around
  // every path without changing how it is drawn.
  map = L.map(container.value, {
    renderer: L.canvas({ tolerance: 10 }),
    maxZoom: MAP_MAX_ZOOM,
    // The view is hard-locked to the Flensburg area: it cannot be panned
    // past the bounds, and zooming out stops once the bounds fill the view.
    maxBounds: MAP_BOUNDS,
    maxBoundsViscosity: 1.0,
  }).setView(DEFAULT_CENTER, DEFAULT_ZOOM)
  window.addEventListener('keydown', onKeydown)

  L.tileLayer(OSM_TILE_URL, {
    maxNativeZoom: OSM_TILE_MAX_ZOOM,
    maxZoom: MAP_MAX_ZOOM,
    attribution: OSM_TILE_ATTRIBUTION,
  }).addTo(map)

  osmFeatureLayer = new OsmFeatureLayer({
    map,
    onEditNode,
    onSelect: () => userNodeLayer?.bringToFront(),
  })
  userNodeLayer = new UserNodeLayer({
    map,
    onEditNode,
    getOsmTags: (providerNodeId) => osmData.tagsById?.get(providerNodeId) ?? {},
  })
  routingLayer = new RoutingLayer(map)
  nodeGroupLayer = new NodeGroupLayer(map)
  pendingNodeLayer = new PendingNodeLayer(map)

  // Moving or zooming the map rebuilds the layers but never deselects; only
  // a click on empty space (no feature hit) drops the selection.
  map.on('click', (event: L.LeafletMouseEvent) => {
    if (clickOnFeature) {
      clickOnFeature = false
      return
    }
    if (routing.mode) {
      routing.setPoint({ latitude: event.latlng.lat, longitude: event.latlng.lng })
      return
    }
    if (createMode.value || creating.value) {
      if (!creating.value) placePendingNode(event.latlng)
      return
    }
    if (selectedProviderNodeId !== undefined) {
      clearSelection()
      emit('deselect-node')
    } else if (selectedGroupId.value !== undefined) {
      clearSelection()
      emit('deselect-relation')
    }
  })

  map.on('moveend', scheduleRenderLayers)
  void loadOsmFeatures()
  void userNodes.load()
  void nodeGroups.load()
  // Live map updates: node and relation approvals publish on the Mercure
  // hub and trigger a reload of the user nodes and node relations in every
  // connected client.
  userNodes.subscribeToUpdates()
  nodeGroups.subscribeToUpdates()

  // The view always starts on Flensburg and is never re-centered onto the
  // visitor's position; only the locate button can move it onto a fix, and
  // only when that fix lies inside the locked area (see geolocation.ts).
  if (props.previewCenter) {
    map.setView([props.previewCenter.latitude, props.previewCenter.longitude], props.previewCenter.zoom ?? FOCUS_ZOOM)
  }
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown)
  if (renderTimer) {
    clearTimeout(renderTimer)
  }
  osmFeatureLayer?.destroy()
  nodeGroupLayer?.destroy()
  userNodeLayer?.destroy()
  pendingNodeLayer?.destroy()
  routingLayer?.destroy()
  locationLayers.accuracyCircle?.remove()
  locationLayers.marker?.remove()
  map?.remove()
  map = undefined
  osmFeatureLayer = undefined
  nodeGroupLayer = undefined
  userNodeLayer = undefined
  pendingNodeLayer = undefined
  routingLayer = undefined
  locationLayers = {}
})
</script>

<template>
  <div ref="container" class="map" :class="{ 'create-mode': createMode, 'routing-mode': routing.mode }" />
  <Button
    class="locate-button"
    icon="pi pi-map-marker"
    severity="secondary"
    :aria-label="t('map.locate.button')"
    :title="t('map.locate.button')"
    @click="locateSelf"
  />
  <!-- While nodes are being drawn, only the batch can be accepted (the
       observation panel opens then) or cancelled. -->
  <div v-if="creation && !batchAccepted" class="draw-controls">
    <Button
      :label="t('nodeEditor.cancel')"
      severity="secondary"
      outlined
      @click="abortCreation"
    />
    <Button
      class="observation-primary-action"
      :label="t('map.create.confirm')"
      @click="acceptBatch"
    />
  </div>
  <!-- Routing is browsing, not editing: available to every visitor. -->
  <div class="map-controls">
    <div class="control-buttons">
      <Button
        class="routing-toggle"
        :class="{ active: routing.mode }"
        icon="pi pi-directions"
        :aria-label="t('map.routing.button')"
        :title="t('map.routing.button')"
        :aria-pressed="routing.mode"
        :severity="routing.mode ? 'primary' : 'secondary'"
        :disabled="creating"
        @click="toggleRoutingMode"
      />
      <!-- Adding nodes requires an editor; anonymous visitors can only browse. -->
      <Button
        v-if="auth.canEdit"
        class="create-toggle"
        :class="{ active: createMode }"
        icon="pi pi-plus"
        :aria-label="t('map.create.add')"
        :title="t('map.create.add')"
        :aria-pressed="createMode"
        :severity="createMode ? 'primary' : 'secondary'"
        :disabled="creating"
        @click="toggleCreateMode"
      />
    </div>
    <div role="status">
      <!-- The hint only guides the first placement; once a node is placed,
           the panel takes over. -->
      <p v-if="createMode && !creation" class="map-help">
        <span class="pi pi-info-circle" aria-hidden="true" />
        {{ t('map.create.sectionHint') }}
      </p>
    </div>
    <p v-if="routing.loading" role="status">{{ t('map.routing.calculating') }}</p>
    <p v-if="routing.noRoute" role="alert">{{ t('map.routing.noRoute') }}</p>
    <p v-if="routing.failed" role="alert">{{ t('map.routing.failed') }}</p>
    <p v-if="routeSummary" role="status">{{ routeSummary }}</p>
    <p v-for="(warning, index) in routeWarnings" :key="index" role="alert">
      {{ t('map.routing.unavoidable', { preference: warning }) }}
    </p>
    <p v-if="parentConflict" role="alert">{{ t('map.create.directionConflict') }}</p>
  </div>
</template>

<style scoped>
.map {
  width: 100%;
  height: 100%;
  z-index: 0;
}

.map.create-mode,
.map.create-mode :deep(.leaflet-interactive) {
  cursor: crosshair;
}

.map.routing-mode,
.map.routing-mode :deep(.leaflet-interactive) {
  cursor: crosshair;
}

.map-controls {
  position: absolute;
  z-index: 1000;
  top: calc(5.5rem + env(safe-area-inset-top));
  left: 0.75rem;
  max-width: min(20rem, calc(100vw - 1.5rem));
  pointer-events: none;
}

.control-buttons {
  display: flex;
  gap: 0.5rem;
}

.control-buttons > *,
.map-controls > p {
  pointer-events: auto;
}

.map-controls p {
  margin: 0.5rem 0;
  padding: 0.5rem 0.75rem;
  background: var(--p-content-background);
  border-radius: var(--p-content-border-radius);
  box-shadow: 0 2px 6px #0002;
  font-size: 0.875rem;
}

.map-help {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

.create-toggle.active,
.routing-toggle.active {
  background: var(--p-primary-color, #059669);
  border-color: var(--p-primary-color, #059669);
  color: var(--p-primary-contrast-color, #fff);
  outline: 2px solid var(--p-primary-color, #059669);
  outline-offset: 2px;
}

/* Bottom-right corner: clear of the top-left zoom and create controls and
   the top-center status chip. */
.locate-button {
  position: absolute;
  z-index: 1000;
  bottom: calc(0.75rem + env(safe-area-inset-bottom));
  right: calc(0.75rem + env(safe-area-inset-right));
  box-shadow: 0 2px 6px #0002;
}

/* The drawing step's actions float at the bottom center, where the
   observation panel will appear after accepting: large tap targets with
   clear distance from the viewport edge. */
.draw-controls {
  --p-button-outlined-secondary-color: var(--p-text-color);

  position: absolute;
  z-index: 1000;
  bottom: calc(2rem + env(safe-area-inset-bottom));
  left: 50%;
  transform: translateX(-50%);
  display: flex;
  gap: 0.5rem;
  padding: 0.375rem;
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
  background: var(--p-content-background);
  box-shadow: var(--p-overlay-popover-shadow);
}

.draw-controls .p-button {
  min-block-size: 44px;
  min-inline-size: 6rem;
}
</style>
