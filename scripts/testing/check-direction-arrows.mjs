// Deterministic browser check; requires npm run dev (set APP_URL to override
// the default http://localhost:5173). API, session, and OSM fixtures are
// intercepted so this check never writes to the development database.
// Checks arrow visibility on selection and deselection, geometry and member
// order, spacing, and click passthrough.
import assert from 'node:assert/strict'
import { chromium, expect } from '@playwright/test'

const APP_URL = process.env.APP_URL ?? 'http://localhost:5173'
// Must match DEFAULT_CENTER / DEFAULT_ZOOM in src/map/mapConfig.ts.
const CENTER = { lat: 54.791, lon: 9.437 }
const ZOOM = 14
// Viewport center in screen pixels; the map keeps DEFAULT_CENTER centered.
const VIEW_CENTER = { x: 640, y: 400 }

// Web Mercator projection to world pixels, matching Leaflet's CRS.
function project(lon, lat, zoom) {
  const scale = 256 * 2 ** zoom
  const x = ((lon + 180) / 360) * scale
  const sinLat = Math.sin((lat * Math.PI) / 180)
  const y = (0.5 - Math.log((1 + sinLat) / (1 - sinLat)) / (4 * Math.PI)) * scale
  return [x, y]
}

// A geojson coordinate as a screen pixel position at the default view.
function screenPos(lon, lat) {
  const [x, y] = project(lon, lat, ZOOM)
  const [cx, cy] = project(CENTER.lon, CENTER.lat, ZOOM)
  return { x: VIEW_CENTER.x + x - cx, y: VIEW_CENTER.y + y - cy }
}

// The fixture's way sample points, placed to land in the viewport at the
// default view (zoom 14 is ~11651 px per degree longitude and ~20200 px per
// degree latitude there). The busy south of the screen is covered by the loop
// and the long street; all fixture lines stay clear of each other's arrow
// sample strips.
const STREET = { name: 'Hammer Weg', lat: 54.7895, lonWest: 9.42919, lonEast: 9.44481 }
const LONG_STREET = { lat: 54.77219, lonWest: 9.38776, lonEast: 9.48624 }
const LOOP = { lonWest: 9.39353, lonEast: 9.44503, latTop: 54.78704, latBottom: 54.77466 }
const RELATION = { lat: 54.80011, lonWest: 9.4326, lonEast: 9.4414 }
// A bent street (west leg around a corner to the north) north-west of the
// screen center, clear of every other fixture line: the preview-follows-
// the-street scenario places its two nodes on the two legs, so only a line
// along the street's own geometry connects them around the corner.
const BEND = { latLeg: 54.795, latNorth: 54.797, lonWest: 9.436, lonCorner: 9.44 }
// One street that OSM splits into two ways at a junction (a section
// boundary), clear of every other fixture line: the split-street scenario
// places one node on each way, so the batch has two parent ways that chain
// into the one street.
const SPLIT = { lat: 54.805, lonWest: 9.43, lonCorner: 9.4375, latNorth: 54.8065 }
// One street split into three ways — the west part, the short crossroad
// section (Cross Street crosses its junctions), and the continuation
// running diagonally north-east — so its two outer ways share no endpoint.
// The bridge scenario places nodes on the outer ways only: the chaining
// must bridge over the memberless crossroad section.
const BRIDGE = { lat: 54.8025, lonWest: 9.43, lonCross1: 9.436, lonCross2: 9.439, latNorth: 54.8055, lonEast: 9.445, latCrossSouth: 54.8005, latCrossNorth: 54.8045 }

// The relation-mode preview is placed roughly north-west of the screen center
// where no fixture renders.
const PREVIEW = { xA: 400, xB: 500, y: 280 }

let reverseStreet = false

const fixture = () => ({
  type: 'FeatureCollection',
  features: [
    {
      type: 'Feature',
      id: 'w-street',
      properties: { name: STREET.name, highway: 'residential' },
      geometry: {
        type: 'LineString',
        coordinates: reverseStreet
          ? [[STREET.lonEast, STREET.lat], [STREET.lonWest, STREET.lat]]
          : [[STREET.lonWest, STREET.lat], [STREET.lonEast, STREET.lat]],
      },
    },
    {
      type: 'Feature',
      id: 'w-long-street',
      properties: { highway: 'residential' },
      geometry: { type: 'LineString', coordinates: [[LONG_STREET.lonWest, LONG_STREET.lat], [LONG_STREET.lonEast, LONG_STREET.lat]] },
    },
    {
      type: 'Feature',
      id: 'w-roundabout',
      properties: { highway: 'residential' },
      geometry: {
        type: 'LineString',
        coordinates: [
          [LOOP.lonWest, LOOP.latTop], [LOOP.lonEast, LOOP.latTop],
          [LOOP.lonEast, LOOP.latBottom], [LOOP.lonWest, LOOP.latBottom],
          [LOOP.lonWest, LOOP.latTop],
        ],
      },
    },
    {
      type: 'Feature',
      id: 'w-bend',
      properties: { highway: 'residential' },
      geometry: {
        type: 'LineString',
        coordinates: [
          [BEND.lonWest, BEND.latLeg], [BEND.lonCorner, BEND.latLeg],
          [BEND.lonCorner, BEND.latNorth],
        ],
      },
    },
    {
      type: 'Feature',
      id: 'w-split-a',
      properties: { name: 'Split Street', highway: 'residential' },
      geometry: {
        type: 'LineString',
        coordinates: [[SPLIT.lonWest, SPLIT.lat], [SPLIT.lonCorner, SPLIT.lat]],
      },
    },
    {
      type: 'Feature',
      id: 'w-split-b',
      properties: { name: 'Split Street', highway: 'residential' },
      geometry: {
        type: 'LineString',
        coordinates: [[SPLIT.lonCorner, SPLIT.lat], [SPLIT.lonCorner, SPLIT.latNorth]],
      },
    },
    {
      type: 'Feature',
      id: 'w-bridge-a',
      properties: { name: 'Bridge Street', highway: 'residential' },
      geometry: {
        type: 'LineString',
        coordinates: [[BRIDGE.lonWest, BRIDGE.lat], [BRIDGE.lonCross1, BRIDGE.lat]],
      },
    },
    {
      type: 'Feature',
      id: 'w-bridge-m',
      properties: { name: 'Bridge Street', highway: 'residential' },
      geometry: {
        type: 'LineString',
        coordinates: [[BRIDGE.lonCross1, BRIDGE.lat], [BRIDGE.lonCross2, BRIDGE.lat]],
      },
    },
    {
      type: 'Feature',
      id: 'w-bridge-b',
      properties: { name: 'Bridge Street', highway: 'residential' },
      geometry: {
        type: 'LineString',
        coordinates: [[BRIDGE.lonCross2, BRIDGE.lat], [BRIDGE.lonEast, BRIDGE.latNorth]],
      },
    },
    {
      type: 'Feature',
      id: 'w-cross-1',
      properties: { name: 'Cross Street', highway: 'residential' },
      geometry: {
        type: 'LineString',
        coordinates: [[BRIDGE.lonCross1, BRIDGE.latCrossSouth], [BRIDGE.lonCross1, BRIDGE.latCrossNorth]],
      },
    },
  ],
})

const groups = [{
  id: 1,
  name: 'Arrow Relation',
  approved: true,
  members: [
    { id: 101, provider: 'OSM', providerNodeId: 'n-west', name: null, tags: [], latitude: RELATION.lat, longitude: RELATION.lonWest },
    { id: 102, provider: 'OSM', providerNodeId: 'n-east', name: null, tags: [], latitude: RELATION.lat, longitude: RELATION.lonEast },
  ],
  area: null,
  tags: [],
  observations: [],
  createdAt: new Date().toISOString(),
  updatedAt: new Date().toISOString(),
}]

const browser = await chromium.launch()
const page = await browser.newPage({ viewport: { width: 1280, height: 800 } })

await page.route('**/data/flensburg.geojson', route => route.fulfill({ json: fixture() }))
// Editing requires an editor session; the check never touches the backend.
await page.route('**/api/me', route => route.fulfill({
  json: { user: { name: 'Check Editor', email: 'check-editor@example.com', roles: ['ROLE_EDITOR'] } },
}))
await page.route('**/api/nodes', route => route.fulfill({ json: [] }))
await page.route('**/api/node-groups', route => route.fulfill({ json: groups }))

// The overlay canvas holds only what the app drew. Map tiles are separate.
async function hasInk(x, y, radius = 1) {
  return page.evaluate(({ x, y, radius }) => {
    const canvas = document.querySelector('.leaflet-overlay-pane canvas')
    if (!canvas) {
      return false
    }
    const rect = canvas.getBoundingClientRect()
    const scale = canvas.width / rect.width
    const x0 = Math.max(0, Math.floor((x - rect.left - radius) * scale))
    const y0 = Math.max(0, Math.floor((y - rect.top - radius) * scale))
    const size = Math.ceil((radius * 2 + 1) * scale)
    const data = canvas.getContext('2d').getImageData(x0, y0, size, size).data
    for (let i = 3; i < data.length; i += 4) {
      if (data[i] >= 90) {
        return true
      }
    }
    return false
  }, { x, y, radius })
}

// The pending preview's amber (#d97706): the fixture streets themselves
// render in the theme's primary color, so amber isolates the preview line
// from the street it follows.
async function hasAmber(x, y, radius = 4) {
  return page.evaluate(({ x, y, radius }) => {
    const canvas = document.querySelector('.leaflet-overlay-pane canvas')
    if (!canvas) {
      return false
    }
    const rect = canvas.getBoundingClientRect()
    const scale = canvas.width / rect.width
    const x0 = Math.max(0, Math.floor((x - rect.left - radius) * scale))
    const y0 = Math.max(0, Math.floor((y - rect.top - radius) * scale))
    const size = Math.ceil((radius * 2 + 1) * scale)
    const data = canvas.getContext('2d').getImageData(x0, y0, size, size).data
    for (let i = 0; i < data.length; i += 4) {
      if (data[i + 3] >= 90
        && Math.abs(data[i] - 217) <= 45
        && Math.abs(data[i + 1] - 119) <= 45
        && Math.abs(data[i + 2] - 6) <= 45) {
        return true
      }
    }
    return false
  }, { x, y, radius })
}

// Counts clusters of arrowhead-colored columns in a horizontal band, or rows
// in a vertical band. Long lines carry several arrowheads, so the band must
// contain several separated clusters (one per arrowhead's off-line wing).
async function countClusters({ horizontal, from, to, fixed }) {
  return page.evaluate(({ horizontal, from, to, fixed }) => {
    const canvas = document.querySelector('.leaflet-overlay-pane canvas')
    if (!canvas) {
      return 0
    }
    const rect = canvas.getBoundingClientRect()
    const scale = canvas.width / rect.width
    const a0 = Math.floor((from - rect[horizontal ? 'left' : 'top']) * scale)
    const b0 = Math.floor((fixed - 1 - rect[horizontal ? 'top' : 'left']) * scale)
    const length = Math.ceil((to - from + 1) * scale)
    const size = 3
    // getImageData bounds are clamped; short bands still sample correctly.
    const data = canvas.getContext('2d').getImageData(
      Math.max(0, horizontal ? a0 : b0), Math.max(0, horizontal ? b0 : a0),
      horizontal ? length : size, horizontal ? size : length,
    ).data
    const rowMatches = []
    for (let step = 0; step < length; step++) {
      let match = false
      for (let k = 0; k < size; k++) {
        const i = (horizontal ? k * length + step : step * size + k) * 4
        if (data[i + 3] >= 90) {
          match = true
          break
        }
      }
      rowMatches.push(match)
    }
    let clusters = 0
    let gap = Infinity
    for (const match of rowMatches) {
      if (match) {
        if (gap >= 40) {
          clusters += 1
        }
        gap = 0
      } else {
        gap += 1
      }
    }
    return clusters
  }, { horizontal, from, to, fixed })
}

// A chevron opens behind its center: the wing back vertices sit 6px off
// the line BEHIND the arrowhead's center, while the tip only touches the
// line AHEAD of it (see drawDirectionArrows, chevron half size 6px). So a
// block of arrowhead pixels 6px off the line exists only on the direction
// of travel's back side for a horizontal line (east = west of the center).
// The opposite side stays empty there (verified against the rendered pixel
// map: only the tip's approach, closer to the line, reaches it).
function arrowSample(midX, lineY, east) {
  return east ? { x: midX - 6, y: lineY - 6 } : { x: midX + 6, y: lineY - 6 }
}

function emptySideSample(midX, lineY, east) {
  return east ? { x: midX + 8, y: lineY - 7 } : { x: midX - 8, y: lineY - 7 }
}

async function assertHorizontalArrowDirection(midX, lineY, expectEast) {
  const back = arrowSample(midX, lineY, expectEast)
  const empty = emptySideSample(midX, lineY, expectEast)
  await expect.poll(() => hasInk(back.x, back.y)).toBe(true)
  const opposite = await hasInk(empty.x, empty.y)
  assert.equal(opposite, false, `no arrowhead color ahead of the arrowhead (line y=${lineY})`)
}

const streetWest = screenPos(STREET.lonWest, STREET.lat)
const relationWest = screenPos(RELATION.lonWest, RELATION.lat)

const streetMid = (streetWest.x + screenPos(STREET.lonEast, STREET.lat).x) / 2
const relationMid = (relationWest.x + screenPos(RELATION.lonEast, RELATION.lat).x) / 2
const streetWing = arrowSample(streetMid, streetWest.y, true)
const relationWing = arrowSample(relationMid, relationWest.y, true)
const drawer = page.locator('.p-drawer')

async function closeSelection() {
  await drawer.getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(drawer).toHaveCount(0)
}

async function selectLine(x, y) {
  await expect.poll(() => hasInk(x, y)).toBe(true)
  await page.mouse.click(x, y)
  await expect(drawer).toBeVisible()
}

try {
  await page.goto(APP_URL)
  const add = page.getByRole('button', { name: 'Add node', exact: true })
  await expect(add).toBeVisible()
  await expect.poll(() => hasInk(streetMid, streetWest.y)).toBe(true)
  await expect.poll(() => hasInk(relationMid, relationWest.y)).toBe(true)
  assert.equal(await hasInk(streetWing.x, streetWing.y), false, 'unselected way has no arrows')
  assert.equal(await hasInk(relationWing.x, relationWing.y), false, 'unselected relation has no arrows')

  await selectLine(streetMid, streetWest.y)
  await expect(drawer.filter({ hasText: STREET.name })).toBeVisible()
  await assertHorizontalArrowDirection(streetMid, streetWest.y, true)
  assert.equal(await hasInk(relationWing.x, relationWing.y), false, 'selection leaves other lines without arrows')
  // A click on an existing arrow wing still reaches the selected way.
  await page.mouse.click(streetWing.x, streetWing.y)
  await expect(drawer.filter({ hasText: STREET.name })).toBeVisible()
  await closeSelection()
  await expect.poll(() => hasInk(streetWing.x, streetWing.y)).toBe(false)

  await selectLine(relationMid, relationWest.y)
  await assertHorizontalArrowDirection(relationMid, relationWest.y, true)
  await closeSelection()
  await expect.poll(() => hasInk(relationWing.x, relationWing.y)).toBe(false)

  const longWest = screenPos(LONG_STREET.lonWest, LONG_STREET.lat)
  const longEast = screenPos(LONG_STREET.lonEast, LONG_STREET.lat)
  await selectLine(350, longWest.y)
  await expect.poll(() =>
    countClusters({ horizontal: true, from: longWest.x + 40, to: longEast.x - 40, fixed: longWest.y - 5 }),
  ).toBeGreaterThanOrEqual(3)
  await closeSelection()

  const loopWest = screenPos(LOOP.lonWest, LOOP.latTop)
  const loopEast = screenPos(LOOP.lonEast, LOOP.latTop)
  const loopSouth = screenPos(LOOP.lonEast, LOOP.latBottom)
  await selectLine(350, loopWest.y)
  await expect.poll(() =>
    countClusters({ horizontal: true, from: loopWest.x + 40, to: loopEast.x - 40, fixed: loopWest.y - 5 }),
  ).toBeGreaterThanOrEqual(2)
  await expect.poll(() =>
    countClusters({ horizontal: false, from: loopEast.y + 40, to: loopSouth.y - 40, fixed: loopEast.x + 5 }),
  ).toBeGreaterThanOrEqual(2)

  reverseStreet = true
  await page.reload()
  await selectLine(streetMid, streetWest.y)
  await assertHorizontalArrowDirection(streetMid, streetWest.y, false)
  await closeSelection()

  await add.click()
  await expect(add).toHaveAttribute('aria-pressed', 'true')
  await page.mouse.click(PREVIEW.xA, PREVIEW.y)
  await page.mouse.click(PREVIEW.xB, PREVIEW.y)
  await expect.poll(() => hasInk(PREVIEW.xA + 20, PREVIEW.y, 5)).toBe(true)
  const previewWing = arrowSample((PREVIEW.xA + PREVIEW.xB) / 2, PREVIEW.y, true)
  assert.equal(await hasInk(previewWing.x, previewWing.y), false, 'preview has no arrows')

  // A batch collected on a single way shows its direction while collecting
  // (parent-direction inheritance): placed opposite to the reversed
  // street's direction, the preview arrows run with the street. The
  // parentless preview above stays arrowless.
  await page.keyboard.press('Escape')
  await expect(add).toHaveAttribute('aria-pressed', 'false')
  const streetSpotWest = screenPos(9.43, STREET.lat)
  const streetSpotEast = screenPos(9.434, STREET.lat)
  await add.click()
  await page.mouse.click(streetSpotWest.x, streetSpotWest.y)
  await page.mouse.click(streetSpotEast.x, streetSpotEast.y)
  await assertHorizontalArrowDirection(
    (streetSpotWest.x + streetSpotEast.x) / 2, streetWest.y, false)
  await page.keyboard.press('Escape')
  await expect(add).toHaveAttribute('aria-pressed', 'false')

  // A preview whose nodes sit on one parent way follows that street's own
  // geometry exactly: two placements on the bent street's two legs make the
  // dashed preview run around the corner along the street — amber on both
  // legs between the placements, and none on the straight chord between
  // them (which a chord preview would cover, dashes and arrowhead included).
  const bendOnWestLeg = screenPos(9.4368, BEND.latLeg)
  const bendOnNorthLeg = screenPos(BEND.lonCorner, 54.7968)
  await add.click()
  await page.mouse.click(bendOnWestLeg.x, bendOnWestLeg.y)
  await page.mouse.click(bendOnNorthLeg.x, bendOnNorthLeg.y)
  const bendLegEast = screenPos(9.4393, BEND.latLeg)
  const bendBelowCorner = screenPos(BEND.lonCorner, 54.79535)
  await expect.poll(() => hasAmber(bendLegEast.x, bendLegEast.y)).toBe(true)
  await expect.poll(() => hasAmber(bendBelowCorner.x, bendBelowCorner.y)).toBe(true)
  const bendChordMid = {
    x: (bendOnWestLeg.x + bendOnNorthLeg.x) / 2,
    y: (bendOnWestLeg.y + bendOnNorthLeg.y) / 2,
  }
  assert.equal(await hasAmber(bendChordMid.x, bendChordMid.y, 4), false,
    'preview follows the parent street around the bend, not the chord')
  await page.keyboard.press('Escape')
  await expect(add).toHaveAttribute('aria-pressed', 'false')

  // A relation drawn along one street that OSM splits into two ways (one
  // node placed on each parent way) inherits the chained street's direction
  // too: placed north-leg first and west second, the preview arrows still
  // run with the street (east along the first leg, against the placement
  // order), and the dashed line follows both sections around the junction
  // instead of the straight chord.
  const splitWest = screenPos(9.4315, SPLIT.lat)
  const splitNorth = screenPos(SPLIT.lonCorner, 54.8062)
  await add.click()
  await page.mouse.click(splitNorth.x, splitNorth.y)
  await page.mouse.click(splitWest.x, splitWest.y)
  const splitLegMid = screenPos(9.4345, SPLIT.lat)
  const splitNorthLegMid = screenPos(SPLIT.lonCorner, 54.8057)
  await expect.poll(() => hasAmber(splitLegMid.x, splitLegMid.y)).toBe(true)
  await expect.poll(() => hasAmber(splitNorthLegMid.x, splitNorthLegMid.y)).toBe(true)
  const splitChordMid = {
    x: (splitWest.x + splitNorth.x) / 2,
    y: (splitWest.y + splitNorth.y) / 2,
  }
  assert.equal(await hasAmber(splitChordMid.x, splitChordMid.y, 4), false,
    'split-street preview follows the chained street, not the chord')
  // The slice from the western to the northern node is ~94 px long, so the
  // single arrowhead sits at its midpoint, 47 px along the first leg.
  const splitArrowX = splitWest.x + 47
  await assertHorizontalArrowDirection(splitArrowX, splitWest.y, true)
  await page.keyboard.press('Escape')
  await expect(add).toHaveAttribute('aria-pressed', 'false')

  // A placement whose parent way does not chain with the drawn batch's
  // street is rejected: clicking another street places nothing (the single
  // placed node keeps no preview line, where a placed second node would
  // draw the chord) and shows the error message; the next placement on the
  // same street's chained section is accepted and clears the message.
  await add.click()
  await page.mouse.click(splitWest.x, splitWest.y)
  const otherStreet = screenPos(9.438, BEND.latLeg)
  await page.mouse.click(otherStreet.x, otherStreet.y)
  await expect(page.getByRole('alert')).toHaveText('All marked points must lie on one continuous street.')
  const conflictChordMid = {
    x: (splitWest.x + otherStreet.x) / 2,
    y: (splitWest.y + otherStreet.y) / 2,
  }
  assert.equal(await hasAmber(conflictChordMid.x, conflictChordMid.y, 4), false,
    'rejected placement draws no preview line')
  await page.mouse.click(splitNorth.x, splitNorth.y)
  await expect(page.getByRole('alert')).toHaveCount(0)
  await expect.poll(() => hasAmber(splitLegMid.x, splitLegMid.y)).toBe(true)
  await page.keyboard.press('Escape')
  await expect(add).toHaveAttribute('aria-pressed', 'false')

  // Two parts of one street that the chaining only joins through its short
  // crossroad section — no node is placed there, so the parts share no
  // endpoint — must still be accepted: the preview bridges over the
  // section, following the street around the crossroad instead of the
  // chord, with arrowheads along the inherited direction. A click on the
  // crossing street itself is still rejected.
  const bridgeWest = screenPos(9.4325, BRIDGE.lat)
  const bridgeDiagonal = screenPos(9.442, 54.804)
  await add.click()
  await page.mouse.click(bridgeWest.x, bridgeWest.y)
  await page.mouse.click(bridgeDiagonal.x, bridgeDiagonal.y)
  await expect(page.getByRole('alert')).toHaveCount(0)
  const bridgeSectionMid = screenPos((BRIDGE.lonCross1 + BRIDGE.lonCross2) / 2, BRIDGE.lat)
  await expect.poll(() => hasAmber(bridgeSectionMid.x, bridgeSectionMid.y)).toBe(true)
  const bridgeChordMid = {
    x: (bridgeWest.x + bridgeDiagonal.x) / 2,
    y: (bridgeWest.y + bridgeDiagonal.y) / 2,
  }
  assert.equal(await hasAmber(bridgeChordMid.x, bridgeChordMid.y, 4), false,
    'bridged preview follows the street around the crossroad, not the chord')
  // The slice from the western to the diagonal node is ~122 px long, so the
  // single arrowhead sits at its midpoint, ~61 px along — on the bridged
  // crossroad section, still horizontal, pointing east.
  await assertHorizontalArrowDirection(bridgeWest.x + 61, bridgeWest.y, true)
  const crossStreet = screenPos(BRIDGE.lonCross1, 54.8035)
  await page.mouse.click(crossStreet.x, crossStreet.y)
  await expect(page.getByRole('alert'))
    .toHaveText('All marked points must lie on one continuous street.')
  await page.keyboard.press('Escape')
  await expect(add).toHaveAttribute('aria-pressed', 'false')

  console.log('PASS: direction arrows follow selection, keep clicks passing through, and follow line geometry')
} finally {
  await browser.close()
}
