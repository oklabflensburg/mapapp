// Requires the dev server; fixtures never write to the development database.
import { chromium, expect } from '@playwright/test'

const browser = await chromium.launch()
const appUrl = process.env.APP_URL ?? 'http://localhost:5173'

// The admin relation review screens link the frontend preview with
// ?nodeGroup=<id>: the map then draws only that pending relation (plus
// approved ones), so an overlapping pending observation cannot cover the
// one under review. The pending relation renders amber; approved green.

// Two pending relations far apart (the reviewed one around 54.791, the
// other around 54.770 — off-screen at zoom 18) and one approved relation
// next to the reviewed one.
const reviewedGroup = {
  id: 101, name: 'Reviewed part',
  members: memberRange(54.7908, 9.4368),
  area: null,
  tags: [{ key: 'sidewalk.left.width', value: '<150' }],
  observations: [{ key: 'sidewalk.left.width', value: '<150' }],
  approved: false,
  createdAt: '2026-10-20T10:00:00Z', updatedAt: '2026-10-20T10:00:00Z',
}
const otherPendingGroup = {
  id: 102, name: 'Other pending part',
  members: memberRange(54.7700, 9.4368),
  area: null,
  tags: [{ key: 'sidewalk.left.width', value: '<80' }],
  observations: [{ key: 'sidewalk.left.width', value: '<80' }],
  approved: false,
  createdAt: '2026-10-20T10:00:00Z', updatedAt: '2026-10-20T10:00:00Z',
}
const approvedGroup = {
  id: 103, name: 'Approved part',
  members: memberRange(54.7912, 9.4368),
  area: null,
  tags: [{ key: 'surface', value: 'asphalt' }],
  observations: [],
  approved: true,
  createdAt: '2026-10-20T10:00:00Z', updatedAt: '2026-10-20T10:00:00Z',
}

function memberRange(latitude, longitude) {
  return [
    { id: 1, provider: 'OSM', providerNodeId: `n-${latitude}-1`, name: null, tags: [], latitude, longitude },
    { id: 2, provider: 'OSM', providerNodeId: `n-${latitude}-2`, name: null, tags: [], latitude: latitude + 0.0004, longitude: longitude + 0.0006 },
  ]
}

function strokePresent(page, rgb) {
  return page.locator('.leaflet-overlay-pane canvas').evaluateAll((canvases, stroke) =>
    canvases.some(canvas => {
      const pixels = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data
      for (let i = 0; i < pixels.length; i += 4) {
        if (pixels[i + 3] > 200 && stroke.every((v, channel) => Math.abs(pixels[i + channel] - v) <= 2)) return true
      }
      return false
    }), rgb)
}

async function openMap(query) {
  const page = await browser.newPage({ viewport: { width: 1280, height: 800 } })
  await page.route('**/data/flensburg.geojson', route =>
    route.fulfill({ json: { type: 'FeatureCollection', features: [] } }))
  await page.route('**/api/me', route =>
    route.fulfill({ json: { user: { name: 'Admin', email: 'admin@example.test', roles: ['ROLE_ADMIN'] } } }))
  await page.route('**/api/nodes', route => route.fulfill({ json: [] }))
  await page.route('**/api/node-groups', route =>
    route.fulfill({ json: [reviewedGroup, otherPendingGroup, approvedGroup] }))
  await page.goto(`${appUrl}/?${query}`)
  return page
}

const AMBER = [217, 119, 6]
const GREEN = [46, 125, 50]

try {
  // The review preview (?nodeGroup=101) centered on the reviewed relation:
  // its amber line and the approved green line render…
  const review = await openMap('lat=54.791&lon=9.437&zoom=18&nodeGroup=101')
  await expect.poll(() => strokePresent(review, AMBER), { message: 'reviewed pending relation renders' }).toBe(true)
  await expect.poll(() => strokePresent(review, GREEN), { message: 'approved relation still renders in review preview' }).toBe(true)
  await review.close()

  // …and centered on the other pending relation: its amber line stays
  // hidden, because only the relation under review is pending on the map.
  const elsewhere = await openMap('lat=54.770&lon=9.437&zoom=18&nodeGroup=101')
  await expect.poll(() => strokePresent(elsewhere, AMBER), { message: 'other pending relation is hidden in review preview' }).toBe(false)
  await elsewhere.close()

  // Without the review parameter every pending relation renders: the other
  // pending relation's amber line shows again (control).
  const browsing = await openMap('lat=54.770&lon=9.437&zoom=18')
  await expect.poll(() => strokePresent(browsing, AMBER), { message: 'all pending relations render while browsing' }).toBe(true)
  await browsing.close()

  console.log('PASS: the review preview shows only the pending relation under review')
} finally {
  await browser.close()
}
