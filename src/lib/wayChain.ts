// A street in OSM is regularly split into several ways — at intersections and
// wherever its tags change — so a relation drawn along a street often has
// members on several parent ways that all belong to one continuous street
// line. Chaining joins such way geometries into that one line, so a
// relation's line can follow the street across the section boundaries
// instead of falling back to straight chords between its members.

// Ways split at a shared OSM node carry identical coordinates; a tiny
// epsilon keeps the endpoint match robust against export rounding.
const EPSILON = 1e-9

function samePoint(a: [number, number], b: [number, number]): boolean {
  return Math.abs(a[0] - b[0]) <= EPSILON && Math.abs(a[1] - b[1]) <= EPSILON
}

// The geometries and street names the chaining walks through: the parent
// ways (with placed members), how to resolve any way's LineString and its
// `name`, and which ways share an endpoint coordinate.
export interface StreetChainSources {
  parentIds: string[]
  geometryOf: (id: string) => [number, number][] | undefined
  nameOf: (id: string) => string | null
  waysAt: (endpoint: [number, number]) => string[]
}

/**
 * The parent ways joined into one continuous street line, growing at both
 * ends, or undefined when they do not form one street. Parents attach
 * directly when they share an endpoint. An end without a matching parent
 * continues through exactly one *intermediate* way of the same street name
 * — the street's own section at a crossroad the editor placed no node on —
 * so two parts of one street chain across it; a section whose way carries
 * a different name, or several candidates at a junction (a fork, a
 * crossroad of same-named ways), is ambiguous and stops the growth. Every
 * parent must end up attached; intermediate ways only bridge. The parents
 * are ordered by their ids first, so the line — and with it the inherited
 * direction — is the same whatever order the nodes were placed in.
 */
export function chainStreetWays(sources: StreetChainSources): [number, number][] | undefined {
  const { parentIds, geometryOf, nameOf, waysAt } = sources
  const parents = [...new Set(parentIds)].sort()
  if (parents.length === 0) {
    return undefined
  }
  const geometries = new Map<string, [number, number][]>()
  for (const id of parents) {
    const way = geometryOf(id)
    if (way === undefined || way.length < 2) {
      return undefined
    }
    geometries.set(id, way)
  }
  const names = parents.map(nameOf)
  const streetName = names.every(name => name !== null && name === names[0]) ? names[0] : null

  const attached = new Set<string>([parents[0]!])
  const chain = geometries.get(parents[0]!)!.map(coordinate =>
    [coordinate[0], coordinate[1]] as [number, number])

  // Joins the way onto the chain's end, oriented to continue the line and
  // dropping the shared junction coordinate; a way folded onto the junction
  // (both endpoints there) cannot attach.
  const attach = (id: string, atBack: boolean): boolean => {
    const way = geometries.get(id)
    if (way === undefined) {
      return false
    }
    const junction = atBack ? chain[chain.length - 1]! : chain[0]!
    const startsAtJunction = samePoint(way[0]!, junction)
    const endsAtJunction = samePoint(way[way.length - 1]!, junction)
    if (startsAtJunction && endsAtJunction) {
      return false
    }
    if (!startsAtJunction && !endsAtJunction) {
      return false
    }
    const oriented = endsAtJunction ? way.slice().reverse() : way.slice()
    const piece = atBack ? oriented.slice(1) : oriented.slice(0, -1)
    if (atBack) {
      chain.push(...piece)
    } else {
      chain.unshift(...piece)
    }
    attached.add(id)
    return true
  }

  // One growth attempt at one end: a remaining parent that touches the
  // end's junction, or — without one — the single same-named intermediate
  // that continues the street there.
  const growEnd = (atBack: boolean): boolean => {
    const junction = atBack ? chain[chain.length - 1]! : chain[0]!
    const parentCandidates = parents.filter(id =>
      !attached.has(id) && geometries.has(id)
      && (samePoint(geometries.get(id)![0]!, junction)
        || samePoint(geometries.get(id)![geometries.get(id)!.length - 1]!, junction)))
    if (parentCandidates.length === 1) {
      return attach(parentCandidates[0]!, atBack)
    }
    if (parentCandidates.length > 1 || streetName === null) {
      return false
    }
    const bridging = waysAt(junction).filter(id => {
      if (attached.has(id) || parents.includes(id)) {
        return false
      }
      if (nameOf(id) !== streetName) {
        return false
      }
      const way = geometryOf(id)
      if (way === undefined || way.length < 2) {
        return false
      }
      geometries.set(id, way)
      return true
    })
    if (bridging.length !== 1) {
      return false
    }
    return attach(bridging[0]!, atBack)
  }

  let grew = true
  while (grew) {
    grew = growEnd(true) || growEnd(false)
  }
  return parents.every(id => attached.has(id)) ? chain : undefined
}
