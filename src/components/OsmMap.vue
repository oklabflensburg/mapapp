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
import { useSettingsStore } from '../stores/settings'
import '../map/leafletIcons'
import {
  DEFAULT_CENTER,
  DEFAULT_ZOOM,
  FOCUS_ZOOM,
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
import { RoutingLayer } from '../map/routingLayer'
import { useRoutingStore } from '../stores/routing'
import { locateUser, type LocationLayers, type MapStatus } from '../map/geolocation'

// When set, the map starts centered on this position instead of the visitor's
// location and skips the locating status flow.
const props = defineProps<{
  previewCenter?: { latitude: number; longitude: number; zoom?: number }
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
const createMode = ref(false)
const creating = ref(false)
const createFailed = ref(false)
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

// Selects a relation: its whole area is highlighted and any node highlight
// is dropped. Exposed so the view highlights a relation that was opened from
// the node panel.
function selectRelation(group: NodeGroup): void {
  clearSelection()
  selectedGroupId.value = group.id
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
    parentKey: parent ? nodeKey(parent) : undefined,
    parent: parent
      ? parent.id !== undefined
        ? { id: parent.id }
        : { providerNodeId: parent.providerNodeId, latitude: target!.latitude, longitude: target!.longitude }
      : undefined,
  }
  pendingNodes.value = [...pendingNodes.value, node]
  pendingNodeLayer?.render(pendingNodes.value)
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

    // Corrected direction first: members listed along the parent way when
    // the batch has a single parent way, placement order otherwise.
    const way = batchParentWay.value
    const orderedSaved = way === null ? savedBatchNodes.value : orderByWayDirection(savedBatchNodes.value, way)
    const memberReferences = orderedSaved.map((node) => ({ id: node.id }))

    let firstSavedGroup: NodeGroup | null = null
    for (const { tag, translations } of observationTags) {
      const group = await nodeGroups.save({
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
      firstSavedGroup ??= group
    }

    // A range without observations still becomes its relation: the placed
    // nodes stay connected as a street part, and the relation editor that
    // opens afterwards collects the observations (a drafted name stays the
    // relation's metadata).
    if (observationTags.length === 0) {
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

function finishBatch(): void {
  pendingNodes.value = []
  savedBatchNodes.value = []
  placedParents.value = {}
  createFailed.value = false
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
// The way-direction arrows follow the visitor's client-side setting.
const settings = useSettingsStore()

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

// The one parent way whose direction the new relation adopts: when every
// node of the batch belongs to the same OSM way (the street the part lies
// on), the relation inherits that way's direction (see
// specs/map-editing/relation-parent-direction/spec.md); any other parent
// mix leaves direction to the placement order.
const batchParentWay = computed<[number, number][] | null>(() => {
  if (!createMode.value && !creating.value) {
    return null
  }
  const batch = [...savedBatchNodes.value, ...pendingNodes.value]
  if (batch.length === 0) {
    return null
  }
  const keys = batch.map((node): string | undefined => {
    if ('parentKey' in node && node.parentKey !== undefined) {
      return node.parentKey
    }
    const parents = (node as UserNode).parents
    return parents?.[0] ? nodeKey(parents[0]) : undefined
  })
  const [shared] = [...new Set(keys)]
  if (shared === undefined || shared === null || !shared.startsWith('OSM:')) {
    return null
  }
  return osmData.lineStringById.get(shared.slice('OSM:'.length)) ?? null
})

// Ordered batch nodes: along the parent way when its direction applies,
// placement order otherwise. Used for the preview and the create save.
const orderedBatchNodes = computed(() => {
  if (createMode.value || creating.value) {
    const batch = [...savedBatchNodes.value, ...pendingNodes.value]
    return batchParentWay.value === null ? batch : orderByWayDirection(batch, batchParentWay.value)
  }
  return []
})

// Live preview of the relation being formed: the pending (and already saved)
// batch nodes in edit mode, where two or more nodes become a node relation
// on save. NodeGroupLayer draws the dashed line through them as soon as a
// second node exists; when a parent way's direction applies, it shows
// arrowheads along that inherited direction.
const relationPreviewPoints = computed(() =>
  orderedBatchNodes.value.map((node) => ({ latitude: node.latitude, longitude: node.longitude })))

function renderNodeGroups(): void {
  nodeGroupLayer?.render(nodeGroups.groups, relationPreviewPoints.value, {
    selectedGroupId: selectedGroupId.value,
    onSelect: areasInteractive.value ? onSelectGroup : undefined,
    showArrows: settings.wayDirection,
    previewShowsDirection: batchParentWay.value !== null,
  })
}

// Rebuilds the OSM layer first, then the node-group area lines after it, then
// the user-node markers, and the pending and routing layers last, so they are
// drawn (and hit-tested) in that order on the shared canvas renderer.
function renderLayers(): void {
  osmFeatureLayer?.render({ showArrows: settings.wayDirection })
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
  () => nodeGroups.groups,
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

// Turning the way-direction arrows on or off in the profile settings takes
// effect on the map immediately.
watch(
  () => settings.wayDirection,
  () => renderLayers(),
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

  if (props.previewCenter) {
    map.setView([props.previewCenter.latitude, props.previewCenter.longitude], props.previewCenter.zoom ?? FOCUS_ZOOM)
  } else {
    locationLayers = locateUser(() => map, (status) => emit('status', status), locationLayers)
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
      class="draw-cancel"
      icon="pi pi-times"
      severity="danger"
      :aria-label="t('map.create.abort')"
      :title="t('map.create.abort')"
      @click="abortCreation"
    />
    <Button
      class="draw-accept"
      icon="pi pi-check"
      severity="success"
      :aria-label="t('map.create.confirm')"
      :title="t('map.create.confirm')"
      @click="batchAccepted = true"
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
  position: absolute;
  z-index: 1000;
  bottom: calc(2rem + env(safe-area-inset-bottom));
  left: 50%;
  transform: translateX(-50%);
  display: flex;
  gap: 1rem;
}

.draw-controls .p-button {
  width: 3.5rem;
  height: 3.5rem;
  border-radius: 50%;
  box-shadow: 0 2px 8px #0003;
}

.draw-controls .p-button .p-button-icon {
  font-size: 1.5rem;
}

/* Solid red/green discs: the two actions read as destructive vs. confirming
   from across the screen. */
.draw-controls .draw-cancel {
  background: var(--p-red-500, #ef4444);
  border-color: var(--p-red-500, #ef4444);
  color: #fff;
}

.draw-controls .draw-accept {
  background: var(--p-green-500, #22c55e);
  border-color: var(--p-green-500, #22c55e);
  color: #fff;
}
</style>
