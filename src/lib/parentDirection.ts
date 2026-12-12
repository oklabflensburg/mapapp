// Direction inheritance from a parent way: a node relation created on one
// OSM way runs in that way's direction (its coordinate order), regardless of
// the order its nodes were placed in. See
// specs/map-editing/relation-parent-direction/spec.md.

export interface DirectionalPoint {
  latitude: number
  longitude: number
}

// A planar (equirectangular) meter position around a reference latitude —
// ample for ordering points along a way.
interface Planar {
  x: number
  y: number
}

const EARTH_RADIUS = 6371008.8

function toPlanar(point: DirectionalPoint, referenceLat: number): Planar {
  return {
    x: (point.longitude * Math.PI / 180) * EARTH_RADIUS * Math.cos(referenceLat * Math.PI / 180),
    y: (point.latitude * Math.PI / 180) * EARTH_RADIUS,
  }
}

// Where a point lands on a way: its along-distance in meters of the way's
// coordinate order, plus the way segment (by its end index) and the fraction
// along it where the point's nearest point lies. `total` is the way's full
// length, so offsets past either end are recognizable against it.
interface WayProjection {
  offset: number
  index: number
  along: number
}

function projectOnWay(point: DirectionalPoint, way: [number, number][]): WayProjection | undefined {
  if (way.length < 2) {
    return undefined
  }
  const referenceLat = way.reduce((sum, coordinate) => sum + coordinate[1], 0) / way.length
  const projected = toPlanar(point, referenceLat)
  let cumulative = 0
  let best: WayProjection & { distance: number } | undefined
  let previous = toPlanar({ latitude: way[0]![1], longitude: way[0]![0] }, referenceLat)
  for (let i = 1; i < way.length; i++) {
    const current = toPlanar({ latitude: way[i]![1], longitude: way[i]![0] }, referenceLat)
    const dx = current.x - previous.x
    const dy = current.y - previous.y
    const lengthSquared = dx * dx + dy * dy
    if (lengthSquared > 0) {
      const along = Math.min(1, Math.max(0,
        ((projected.x - previous.x) * dx + (projected.y - previous.y) * dy) / lengthSquared))
      const nearestX = previous.x + dx * along
      const nearestY = previous.y + dy * along
      const distance = (projected.x - nearestX) ** 2 + (projected.y - nearestY) ** 2
      if (best === undefined || distance < best.distance) {
        best = { offset: cumulative + Math.sqrt(lengthSquared) * along, index: i, along, distance }
      }
    }
    cumulative += Math.sqrt(lengthSquared)
    previous = current
  }

  return best
}

/**
 * The position of a point along a way, in meters of the way's coordinate
 * order: the distance from the way's first coordinate to the point's nearest
 * point on the polyline. Points beyond either end clamp to 0 or the total
 * length, so placements past the way's endpoints stay orderable; equal
 * offsets are broken by the caller's stable sort.
 */
export function offsetAlongWay(point: DirectionalPoint, way: [number, number][]): number {
  return projectOnWay(point, way)?.offset ?? 0
}

/**
 * The items ordered ascending along the way's coordinate order (a stable
 * sort; equal offsets keep the incoming order). One call covers the batch
 * both for the preview points and for the members of the create save.
 */
export function orderByWayDirection<T extends DirectionalPoint>(items: T[], way: [number, number][]): T[] {
  const offsets = items.map(item => offsetAlongWay(item, way))
  const order = items.map((_, index) => index)
  order.sort((a, b) => offsets[a]! - offsets[b]!)
  return order.map(index => items[index]!)
}

// The projection's nearest point on its way segment, in the way's own
// [lon, lat] coordinate form.
function nearestCoordinate(way: [number, number][], projection: WayProjection): [number, number] {
  const from = way[projection.index - 1]!
  const to = way[projection.index]!
  return [
    from[0] + (to[0] - from[0]) * projection.along,
    from[1] + (to[1] - from[1]) * projection.along,
  ]
}

/**
 * The parent street's own geometry over the members' range: the street's
 * coordinates between the lowest and the highest member offset (so every
 * member lies on the slice, whatever order they were placed in), with the
 * endpoints interpolated onto those members' nearest points. The slice runs
 * from the first member toward the last — reversed when the relation runs
 * against the street's coordinate order — so the line follows the street
 * exactly while keeping the relation's direction. Undefined when the street
 * has no usable geometry or the members' range collapses onto one point.
 */
export function waySliceBetween(
  members: DirectionalPoint[],
  way: [number, number][],
): [number, number][] | undefined {
  if (members.length < 2 || way.length < 2) {
    return undefined
  }
  const projections = members.map(member => projectOnWay(member, way))
  if (projections.some(projection => projection === undefined)) {
    return undefined
  }
  let from = projections[0]!
  let to = projections[0]!
  for (const projection of projections) {
    if (projection!.offset < from.offset) {
      from = projection!
    }
    if (projection!.offset > to.offset) {
      to = projection!
    }
  }
  if (from.offset === to.offset) {
    return undefined
  }

  const slice: [number, number][] = [nearestCoordinate(way, from)]
  for (let i = from.index; i < to.index; i++) {
    slice.push([way[i]![0], way[i]![1]])
  }
  slice.push(nearestCoordinate(way, to))

  // Consecutive duplicate coordinates (a projection landing exactly on a
  // shared vertex) carry no length; drop them so the line stays clean.
  const deduped = slice.filter((coordinate, index) =>
    index === 0 || coordinate[0] !== slice[index - 1]![0] || coordinate[1] !== slice[index - 1]![1])
  if (deduped.length < 2) {
    return undefined
  }
  const first = projections[0]!
  const last = projections[projections.length - 1]!
  return first.offset < last.offset ? deduped : deduped.slice().reverse()
}
