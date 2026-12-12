import * as L from 'leaflet'
import type { NodeGroup } from '../stores/nodeGroups'
import { waySliceBetween } from '../lib/parentDirection'
import { chainWays } from '../lib/wayChain'
import { drawDirectionArrows } from './directionArrows'

export interface GroupPreviewPoint {
  latitude: number
  longitude: number
}

// A pending relation (no approved tag yet) matches the pending node markers.
const PENDING_COLOR = '#d97706'
const PENDING_LINE_OPTIONS: L.PolylineOptions = {
  color: PENDING_COLOR,
  weight: 2.5,
  opacity: 0.9,
}

// An approved relation reads as published, like an approved node marker.
const APPROVED_COLOR = '#2e7d32'
const APPROVED_LINE_OPTIONS: L.PolylineOptions = {
  ...PENDING_LINE_OPTIONS,
  color: APPROVED_COLOR,
}

// The selected relation's line stands out, so the street part still reads as
// the selected element; the approved/pending color stays recognizable.
const SELECTED_LINE_OVERRIDES: L.PolylineOptions = {
  weight: 4,
}

// How the relation lines behave in a render: which relation is highlighted,
// and whether clicking a line selects its relation (browsing) or passes
// through to the nodes and features beneath (create, relation and routing
// modes).
export interface NodeGroupRenderOptions {
  selectedGroupId?: number
  onSelect?: (group: NodeGroup) => void
  // Whether the collected batch's direction is known (one continuous parent
  // street: a single OSM way, or the batch's way parents chained into one
  // line): the preview then shows arrowheads along the inherited direction
  // (see specs/map-editing/relation-parent-direction/spec.md). A preview
  // without a direction stays arrowless.
  previewShowsDirection?: boolean
  // Resolves an OSM way's LineString geometry by its provider node id, so
  // relation lines whose members' parents are OSM ways follow the street's
  // own geometry — chained across section boundaries — instead of straight
  // chords between the members.
  wayGeometry?: (providerNodeId: string) => [number, number][] | undefined
  // The continuous street line the collected preview belongs to (its OSM
  // way parent, or the chained parents when the batch spans several
  // sections of one street): the dashed preview line then follows the
  // street's geometry too.
  previewWay?: [number, number][]
}

// Dashed preview of the street part being collected in relation mode.
const PREVIEW_LINE_OPTIONS: L.PolylineOptions = {
  ...PENDING_LINE_OPTIONS,
  dashArray: '6 6',
  interactive: false,
}

// Renders every saved relation as the line over its ordered members, drawn
// at a minimal, constant on-screen width — along the parent street's own
// geometry when the members share one OSM way parent, straight chords
// between the members otherwise. The meter-wide backend corridor
// (see backend/src/Service/StreetPartArea.php) exists for routing only —
// rendering the member line keeps the street part visible at every zoom
// level instead of shrinking with the corridor's meters. Lines are rebuilt
// with the other layers so they stay above the OSM features but below the
// node markers on the shared canvas renderer. While browsing, clicking a
// line selects its whole relation; while nodes are being collected into a
// relation (relation mode, or two or more placed nodes in edit mode), the
// line through them is drawn live so the group is visible before it is saved.
export class NodeGroupLayer {
  private readonly map: L.Map
  private layer: L.LayerGroup | undefined

  constructor(map: L.Map) {
    this.map = map
  }

  render(groups: NodeGroup[], previewPoints: GroupPreviewPoint[], options: NodeGroupRenderOptions = {}): void {
    this.layer?.remove()
    this.layer = L.layerGroup().addTo(this.map)

    const { onSelect, selectedGroupId, wayGeometry } = options
    for (const group of groups) {
      const selected = selectedGroupId === group.id
      const color = group.approved ? APPROVED_COLOR : PENDING_COLOR
      // A point observation (a single member) has no member line: it renders
      // as a marker at its anchor instead, colored like a relation line.
      const positions = memberPositions(group, wayGeometry)
      if (!positions && group.members.length === 1) {
        const [member] = group.members
        if (!Number.isFinite(member.latitude) || !Number.isFinite(member.longitude)) {
          continue
        }
        const marker = L.circleMarker([member.latitude, member.longitude], {
          radius: selected ? 7 : 5,
          color,
          weight: 2,
          fillOpacity: 0.6,
          interactive: onSelect !== undefined,
        })
        if (onSelect !== undefined) {
          marker.on('click', () => onSelect(group))
        }
        marker.addTo(this.layer)
        continue
      }
      if (!positions) {
        continue
      }
      const lineOptions = group.approved
        ? { ...APPROVED_LINE_OPTIONS, color }
        : { ...PENDING_LINE_OPTIONS, color }
      const line = L.polyline(positions, {
        ...lineOptions,
        ...(selected ? SELECTED_LINE_OVERRIDES : {}),
        // Without a click handler the lines stay a visual aid whose clicks
        // pass through to the layers beneath.
        interactive: onSelect !== undefined,
      })
      if (onSelect !== undefined) {
        // Clicking a relation's line selects the relation itself, not the
        // node or OSM way under the cursor.
        line.on('click', () => onSelect(group))
      }
      line.addTo(this.layer)
      // Drawn right after their line, so each relation's arrows stay above
      // its own stroke; they never intercept clicks (see directionArrows).
      if (selected) {
        drawDirectionArrows(this.layer, this.map, positions, { color: lineOptions.color })
      }
    }

    if (previewPoints.length >= 2) {
      // With a single parent way the preview runs along that street's own
      // geometry between the placed nodes, exactly like the saved relation's
      // line will; without one it stays the straight chord through them.
      const sliced = options.previewWay !== undefined
        ? waySliceBetween(previewPoints, options.previewWay)
        : undefined
      const positions: L.LatLngTuple[] = sliced !== undefined
        ? sliced.map((coordinate): L.LatLngTuple => [coordinate[1], coordinate[0]])
        : previewPoints.map((point): L.LatLngTuple => [point.latitude, point.longitude])
      L.polyline(positions, PREVIEW_LINE_OPTIONS).addTo(this.layer)
      if (options.previewShowsDirection) {
        drawDirectionArrows(this.layer, this.map, positions, { color: PENDING_COLOR })
      }
    }
  }

  destroy(): void {
    this.layer?.remove()
    this.layer = undefined
  }
}

// The relation's member line in Leaflet's [lat, lon] order, or undefined
// when the members cannot form a line. When the members' parents are all
// OSM ways, the line is that street's own geometry over the members' range —
// the ways chained into one continuous line when the street is split into
// several sections (see chainWays) — following the street exactly instead
// of cutting straight chords between the members (see waySliceBetween);
// anything else (a non-way parent, the geometry missing, or ways that do
// not connect) keeps the line through the ordered members.
function memberPositions(
  group: NodeGroup,
  wayGeometry: ((providerNodeId: string) => [number, number][] | undefined) | undefined,
): L.LatLngTuple[] | undefined {
  const members = group.members
    .filter((member) => Number.isFinite(member.latitude) && Number.isFinite(member.longitude))
  if (members.length < 2) {
    return undefined
  }
  const street = groupStreet(group, wayGeometry)
  if (street !== undefined) {
    const slice = waySliceBetween(members, street)
    if (slice !== undefined) {
      return slice.map((coordinate): L.LatLngTuple => [coordinate[1], coordinate[0]])
    }
  }
  return members.map((member): L.LatLngTuple => [member.latitude, member.longitude])
}

// The group's street line: its members' parent ways, when every parent is
// an OSM way with loaded LineString geometry, chained into one continuous
// line. Undefined when a parent is not an OSM way, its geometry is missing,
// or the ways do not connect unambiguously.
function groupStreet(
  group: NodeGroup,
  wayGeometry: ((providerNodeId: string) => [number, number][] | undefined) | undefined,
): [number, number][] | undefined {
  if (wayGeometry === undefined || (group.parents ?? []).length === 0) {
    return undefined
  }
  const wayIds: string[] = []
  for (const parent of group.parents ?? []) {
    if (parent.provider !== 'OSM') {
      return undefined
    }
    if (!wayIds.includes(parent.providerNodeId)) {
      wayIds.push(parent.providerNodeId)
    }
  }
  const ways = wayIds.map(id => wayGeometry(id))
  if (ways.some(way => way === undefined || way.length < 2)) {
    return undefined
  }
  return chainWays(ways as [number, number][][])
}
