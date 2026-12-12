// A street in OSM is regularly split into several ways — at intersections and
// wherever its tags change — so a relation drawn along a street often has
// members on several parent ways that all belong to one continuous street
// line. Chaining joins such way geometries at their shared endpoints into
// that one line, so a relation's line can follow the street across the
// section boundaries instead of falling back to straight chords between its
// members.

// Ways split at a shared OSM node carry identical coordinates; a tiny
// epsilon keeps the endpoint match robust against export rounding.
const EPSILON = 1e-9

function samePoint(a: [number, number], b: [number, number]): boolean {
  return Math.abs(a[0] - b[0]) <= EPSILON && Math.abs(a[1] - b[1]) <= EPSILON
}

// Joins the one remaining way that matches the chain's end coordinate onto
// that end, dropping the shared junction coordinate. Exactly one remaining
// way must match, with exactly one of its endpoints: no match, several
// candidates (a junction of three or more of the ways) or a way folded onto
// the junction (both endpoints there) is ambiguous and changes nothing.
function attach(chain: [number, number][], remaining: [number, number][][], atBack: boolean): boolean {
  const junction = atBack ? chain[chain.length - 1]! : chain[0]!
  const candidates = remaining.filter(way =>
    samePoint(way[0]!, junction) || samePoint(way[way.length - 1]!, junction))
  if (candidates.length !== 1) {
    return false
  }
  const way = candidates[0]!
  const startsAtJunction = samePoint(way[0]!, junction)
  const endsAtJunction = samePoint(way[way.length - 1]!, junction)
  if (startsAtJunction && endsAtJunction) {
    return false
  }
  const oriented = endsAtJunction ? way.slice().reverse() : way.slice()
  const piece = atBack ? oriented.slice(1) : oriented.slice(0, -1)
  if (atBack) {
    chain.push(...piece)
  } else {
    chain.unshift(...piece)
  }
  remaining.splice(remaining.indexOf(way), 1)
  return true
}

/**
 * The ways joined into one continuous polyline, starting from the first
 * given way and growing at both ends, or undefined when they do not form an
 * unambiguous chain: every way must connect to the growing line through
 * exactly one free endpoint, and each is used exactly once.
 */
export function chainWays(ways: [number, number][][]): [number, number][] | undefined {
  if (ways.length === 0) {
    return undefined
  }
  if (ways.length === 1) {
    return ways[0]!
  }
  const remaining = ways.slice(1)
  const chain = ways[0]!.map(coordinate => [coordinate[0], coordinate[1]] as [number, number])
  while (remaining.length > 0) {
    if (!attach(chain, remaining, true) && !attach(chain, remaining, false)) {
      return undefined
    }
  }
  return chain
}
