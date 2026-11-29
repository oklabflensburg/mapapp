// Deterministic browser check; requires npm run dev. API, session, and OSM
// fixtures are intercepted so this check never writes to the development
// database. Verifies: add mode draws nodes with a bottom accept/cancel bar,
// the observation panel with the auto-opened wizard appears only after
// accepting (no name field or free tag inputs in creation),
// drafts survive further placements,
// Save commits — a single node becomes a plain node, several become an
// observation relation (a range without observations still becomes its
// connecting relation) — cancel and Escape discard unsaved nodes, feature
// clicks keep the child-of-feature behavior, and failed saves retry without
// duplicating.
import assert from 'node:assert/strict'
import { chromium, expect } from '@playwright/test'

const browser = await chromium.launch()
const page = await browser.newPage({ viewport: { width: 1280, height: 800 } })
const center = { lat: 54.791, lng: 9.437 }
const fixture = {
  type: 'FeatureCollection',
  features: [
    { type: 'Feature', id: 'n-fixture', properties: { name: 'Fixture point', amenity: 'bench' }, geometry: { type: 'Point', coordinates: [center.lng, center.lat] } },
    { type: 'Feature', id: 'w-street-a', properties: { name: 'Street Alpha', highway: 'residential' }, geometry: { type: 'LineString', coordinates: [[9.42, 54.797], [9.45, 54.797]] } },
    { type: 'Feature', id: 'w-street-b', properties: { name: 'Street Beta', highway: 'residential' }, geometry: { type: 'LineString', coordinates: [[9.42, 54.793], [9.45, 54.793]] } },
    { type: 'Feature', id: 'w-fixture', properties: { name: 'Fixture building', building: 'yes' }, geometry: { type: 'Polygon', coordinates: [[[9.446, 54.790], [9.449, 54.790], [9.449, 54.792], [9.446, 54.792], [9.446, 54.790]]] } },
  ],
}

// The creation panel drafts observations exclusively through the wizard,
// so the check drives the catalog's aspect types.
const catalog = {
  wayVocabularies: {},
  aspectTypes: [
    { name: 'sidewalk', attributes: [{ key: 'width', kind: 'range', values: ['<1', '>2'], labels: { '<1': '< 1 m', '>2': '> 2 m' } }] },
    { name: 'surface', attributes: [
      { key: 'material', kind: 'choice', values: ['asphalt', 'gravel'] },
      { key: 'condition', kind: 'choice', values: ['smooth', 'rough'] },
    ] },
  ],
}

function pixel(lat, lng) {
  const project = (lat, lng) => {
    const scale = 256 * 2 ** 14
    const sine = Math.sin(lat * Math.PI / 180)
    return [(lng + 180) / 360 * scale, (0.5 - Math.log((1 + sine) / (1 - sine)) / (4 * Math.PI)) * scale]
  }
  const point = project(lat, lng)
  const origin = project(center.lat, center.lng)
  return { x: 640 + point[0] - origin[0], y: 400 + point[1] - origin[1] }
}

const labels = { name: 'Name' }
const values = {}
await page.route('**/api/i18n/tag-keys/*', route => route.fulfill({ json: { labels, values } }))
await page.route('**/api/editing-catalog', route => route.fulfill({ json: catalog }))
const nodes = []
const nodeRequests = []
const groups = []
const groupRequests = []
let failNext = false
let failObservationKey
let nextNodeId = 1
let nextGroupId = 1

const tagListValue = (tags, key) => (tags ?? []).find(tag => tag.key === key)?.value

function withRelations(node) {
  const reference = node.parent
  const parent = reference?.id != null ? nodes.find(n => n.id === reference.id) : reference?.providerNodeId ? {
    id: -1, provider: 'OSM', providerNodeId: reference.providerNodeId, tags: [],
  } : undefined
  return { ...node, parentIds: parent ? [parent.id] : [], parents: parent ? [{
    id: parent.id, provider: parent.provider, providerNodeId: parent.providerNodeId,
    name: tagListValue(parent.tags, 'name') ?? null, tags: parent.tags,
  }] : [], children: [] }
}

await page.route('**/data/flensburg.geojson', route => route.fulfill({ json: fixture }))
// Editing requires an editor session; the check never touches the backend.
await page.route('**/api/me', route => route.fulfill({
  json: { user: { name: 'Check Editor', email: 'check-editor@example.com', roles: ['ROLE_EDITOR'] } },
}))
await page.route('**/api/nodes', async route => {
  if (route.request().method() === 'GET') return route.fulfill({ json: nodes.map(withRelations) })
  const input = route.request().postDataJSON()
  nodeRequests.push(input)
  let node = nodes.find(n => n.provider === input.provider && n.providerNodeId === input.providerNodeId)
  if (!node) {
    node = { id: nextNodeId++, provider: 'local', parentIds: [], childIds: [], createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(), ...input }
    nodes.push(node)
  }
  node.observationTranslations ??= []
  for (const translation of input.translations ?? []) {
    let entry = node.observationTranslations.find(
      candidate => candidate.key === translation.key && candidate.value === translation.value)
    if (!entry) {
      entry = { key: translation.key, value: translation.value, translations: {} }
      node.observationTranslations.push(entry)
    }
    entry.translations[input.translationLocale] = {
      keyTranslation: translation.keyTranslation, valueTranslation: translation.valueTranslation,
    }
  }
  node.tags = input.tags ?? []
  node.observations = input.tags ?? []
  // Simulate a lost response after the write has committed.
  if (failNext) {
    failNext = false
    return route.fulfill({ status: 503, json: { error: 'Simulated failure' } })
  }
  return route.fulfill({ status: 200, json: withRelations(node) })
})
await page.route('**/api/node-groups', async route => {
  if (route.request().method() === 'GET') return route.fulfill({ json: groups })
  const input = route.request().postDataJSON()
  groupRequests.push(input)
  if (failObservationKey && input.tags?.[0]?.key === failObservationKey) {
    return route.fulfill({ status: 503, json: { error: 'Simulated failure' } })
  }
  let group = input.id != null ? groups.find(node => node.id === input.id) : undefined
  if (!group) {
    group = {
      id: nextGroupId++, name: input.name ?? null, members: [], tags: input.tags ?? [],
      observations: input.tags ?? [], createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(),
    }
    groups.push(group)
  }
  group = { ...group, tags: input.tags ?? group.tags, observations: input.tags ?? group.observations, name: input.name ?? null }
  const groupIndex = groups.findIndex(entry => entry.id === group.id)
  if (groupIndex >= 0) {
    groups[groupIndex] = group
  }
  for (const reference of input.members ?? []) {
    const node = nodes.find(n => n.id === reference.id)
    if (node && !group.members.some(member => member.id === node.id)) {
      group.members.push({ id: node.id, provider: node.provider, providerNodeId: node.providerNodeId, name: tagListValue(node.tags, 'name') ?? null, tags: node.tags, latitude: node.latitude, longitude: node.longitude })
      const stored = groups[groups.findIndex(entry => entry.id === group.id)]
      stored.members = group.members
    }
  }
  group.parents = [...new Map(group.members.flatMap(member => withRelations(nodes.find(n => n.id === member.id)).parents).map(parent => [`${parent.provider}:${parent.providerNodeId}`, parent])).values()]
  return route.fulfill({ status: input.id != null ? 200 : 201, json: group })
})

const add = page.getByRole('button', { name: 'Add node', exact: true })
const drawer = page.locator('.p-drawer')
const composer = drawer.locator('.cross-section-composer')
const wizard = composer.locator('.wizard')
const addObservation = composer.getByRole('button', { name: 'Add observation', exact: true })
const wizardBack = wizard.getByRole('button', { name: 'Back', exact: true })
const typeHeading = wizard.getByRole('heading', { name: 'What do you want to observe?', exact: true })
const save = drawer.getByRole('button', { name: 'Save', exact: true })
const abort = drawer.getByRole('button', { name: 'Abort', exact: true })
// The drawing step's bottom bar: accept opens the observation panel, cancel
// discards the drawn batch.
const accept = page.locator('.draw-controls').getByRole('button', { name: 'Confirm', exact: true })
const drawCancel = page.locator('.draw-controls').getByRole('button', { name: 'Cancel', exact: true })

async function ready() {
  await expect(page.locator('.leaflet-overlay-pane canvas')).toBeVisible()
  await expect(add).toBeVisible()
}

async function closeEditor() {
  await drawer.getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(drawer).toBeHidden()
}

// Drafts one observation through the auto-opened wizard: element type,
// position across the way, then one attribute value.
async function selectObservation(type, side, attribute, value) {
  await wizard.getByRole('button', { name: type, exact: true }).click()
  await expect(save).toBeHidden()
  await wizard.getByRole('button', { name: side, exact: true }).click()
  await expect(save).toBeHidden()
  await wizard.getByRole('combobox', { name: attribute, exact: true }).click()
  await page.getByRole('option', { name: value, exact: true }).click()
}

async function submitObservation() {
  await wizard.getByRole('button', { name: 'Add observation', exact: true }).click()
  await expect(wizard).toHaveCount(0)
  await expect(save).toBeEnabled()
}

try {
  await page.goto(process.env.APP_URL ?? 'http://localhost:5173')
  await ready()

  // While nodes are drawn, the panel stays closed: only the bottom bar's
  // accept and cancel actions are offered.
  await add.click()
  await expect(add).toHaveAttribute('aria-pressed', 'true')
  await expect(drawer).toBeHidden()
  const helpHint = page.getByText('Mark a section of a street to add an observation.')
  await expect(helpHint).toBeVisible()
  await page.mouse.click(400, 280)
  // The first placed node hides the hint and shows the drawing actions.
  await expect(helpHint).toBeHidden()
  await expect(drawer).toBeHidden()
  await expect(accept).toBeVisible()
  await expect(drawCancel).toBeVisible()
  await expect(accept).toHaveText('Confirm')
  await expect(drawCancel).toHaveText('Cancel')
  assert.equal(nodeRequests.length, 0, 'drawn nodes are not saved yet')

  // Escape discards the drawn nodes and leaves edit mode.
  await page.keyboard.press('Escape')
  await expect(add).toHaveAttribute('aria-pressed', 'false')
  await expect(drawer).toBeHidden()
  await expect(accept).toHaveCount(0)
  assert.equal(nodeRequests.length, 0, 'escape saves nothing')

  // Accepting the drawn batch opens the panel with the wizard already
  // running.
  await add.click()
  await page.mouse.click(400, 280)
  await accept.click()
  await expect(drawer).toBeVisible()
  await expect(typeHeading).toBeFocused()
  await expect(save).toBeEnabled()
  // The panel flies out over at least three quarters of the screen; wait
  // for the slide-in to finish before measuring.
  await page.waitForTimeout(500)
  const bounds = await drawer.boundingBox()
  assert.ok(bounds.height >= 590 && bounds.y >= 150 && bounds.y + bounds.height <= 801, 'panel covers at least 75% of the screen')
  // Creation mode drafts through the wizard, including after closing it.
  await expect(drawer.getByLabel('Name', { exact: true })).toHaveCount(0)
  await expect(drawer.getByRole('button', { name: 'Add tag', exact: true })).toHaveCount(0)
  await wizardBack.click()
  await expect(wizard).toHaveCount(0)
  await addObservation.click()
  await expect(typeHeading).toBeFocused()
  await wizardBack.click()
  // Without parents the headline stays at its fallback.
  await expect(page.locator('.p-drawer-header')).toContainText('Add node')
  // Further placements go through the map strip left above the panel.
  await page.mouse.click(430, 120)
  await expect(drawer).toBeVisible()
  await expect(wizard).toHaveCount(0)
  await expect(addObservation).toBeEnabled()
  assert.equal(nodeRequests.length, 0, 'placed nodes are not saved yet')

  // Escape discards the placed nodes and leaves edit mode.
  await page.keyboard.press('Escape')
  await expect(add).toHaveAttribute('aria-pressed', 'false')
  await expect(drawer).toBeHidden()
  assert.equal(nodeRequests.length, 0, 'escape saves nothing')

  // A selection survives further placements. Adding it in the wizard saves
  // the range and opens the observation overview directly.
  await add.click()
  await page.mouse.click(400, 280)
  await accept.click()
  await expect(typeHeading).toBeVisible()
  await selectObservation('sidewalk', 'Left', 'width', '> 2 m')
  // A further placement through the map strip extends the range.
  await page.mouse.click(430, 120)
  await expect(wizard.getByRole('combobox', { name: 'width', exact: true })).toContainText('> 2 m')
  await expect(drawer.locator('.observation')).toHaveCount(0)
  await submitObservation()
  await expect(drawer.locator('.observation').first()).toContainText('sidewalk')
  await expect(abort).toHaveCount(0)
  await expect(drawer).toBeVisible()
  const rangeNodes = nodes.length
  assert.equal(rangeNodes, 2, 'both placed nodes are saved')
  assert.deepEqual(nodeRequests.map(request => request.parent), [undefined, undefined])
  assert.equal(groupRequests.length, 1)
  // No name is drafted in creation mode, so the relation stays unnamed
  // metadata and the observation is its only tag.
  assert.equal(groupRequests[0].name, undefined)
  assert.deepEqual(groupRequests[0].tags, [{ key: 'sidewalk.left.width', value: '>2' }])
  assert.deepEqual(groupRequests[0].members.map(member => member.id), nodes.map(node => node.id))
  // The relation editor still edits free tag observations per relation:
  // every drafted observation requires both raw fields before a save can
  // be sent; the removed draft sends nothing.
  await page.getByRole('button', { name: 'Add tag', exact: true }).click()
  await save.click()
  await expect(page.getByRole('alert')).toContainText('Key and value required.')
  await page.getByPlaceholder('Key', { exact: true }).fill('surface')
  await page.getByPlaceholder('Value', { exact: true }).fill('   ')
  await save.click()
  await expect(page.getByRole('alert')).toContainText('Key and value required.')
  assert.equal(groupRequests.length, 1, 'incomplete observations send no relation')
  await page.getByPlaceholder('Value', { exact: true }).fill('rough')
  await page.getByRole('button', { name: 'Remove tag', exact: true }).click()
  await closeEditor()

  // The drawing step's cancel discards the drawn nodes; the mode ends
  // without saving.
  await add.click()
  await page.mouse.click(400, 320)
  await expect(accept).toBeVisible()
  await drawCancel.click()
  await expect(add).toHaveAttribute('aria-pressed', 'false')
  await expect(drawer).toBeHidden()
  assert.equal(nodes.length, 2, 'cancel saves nothing')

  // A single placed node without observations becomes a plain node; the
  // node editor opens for it directly.
  await add.click()
  const singlePoint = { x: 450, y: 340 }
  await page.mouse.click(singlePoint.x, singlePoint.y)
  await accept.click()
  const singleGroups = groupRequests.length
  await save.click()
  await expect(abort).toHaveCount(0)
  await expect(drawer).toBeVisible()
  const single = nodeRequests.at(-1)
  assert.deepEqual(single.tags, [], 'no name tag is drafted anymore')
  assert.equal(single.parent, undefined)
  assert.equal(groupRequests.length, singleGroups, 'a bare single node creates no relation')
  const projected = pixel(single.latitude, single.longitude)
  assert.ok(Math.abs(projected.x - singlePoint.x) < 1 && Math.abs(projected.y - singlePoint.y) < 1, 'marker clicks retain actual click coordinates')
  await page.getByRole('button', { name: 'Add tag', exact: true }).click()
  const observation = page.locator('.tag-row').last()
  const beforeIncomplete = nodeRequests.length
  // Incomplete drafts surface on a save attempt, not by disabling the button.
  await save.click()
  await expect(page.getByRole('alert')).toContainText('Key and value required.')
  await observation.getByLabel('Key translation', { exact: true }).pressSequentially('Surface')
  await expect(observation.getByRole('textbox', { name: 'Key', exact: true })).toHaveValue('surface')
  await observation.getByLabel('Value translation', { exact: true }).pressSequentially('Rough surface')
  await expect(observation.getByRole('textbox', { name: 'Value', exact: true })).toHaveValue('rough_surface')
  await observation.getByLabel('Key translation', { exact: true }).fill('Surface condition')
  await expect(observation.getByRole('textbox', { name: 'Key', exact: true })).toHaveValue('surface_condition')
  // Manual overrides stop automatic updates, even before the first save.
  await observation.getByRole('textbox', { name: 'Key', exact: true }).fill('custom_surface')
  await observation.getByRole('textbox', { name: 'Value', exact: true }).fill('custom_rough')
  await observation.getByLabel('Key translation', { exact: true }).fill('Other surface')
  await observation.getByLabel('Value translation', { exact: true }).fill('Other roughness')
  await expect(observation.getByRole('textbox', { name: 'Key', exact: true })).toHaveValue('custom_surface')
  await expect(observation.getByRole('textbox', { name: 'Value', exact: true })).toHaveValue('custom_rough')
  // Emptying a raw field allows the translation to generate it again.
  await observation.getByRole('textbox', { name: 'Key', exact: true }).fill('')
  await observation.getByRole('textbox', { name: 'Value', exact: true }).fill('')
  await save.click()
  await expect(page.getByRole('alert')).toContainText('Key and value required.')
  await observation.getByLabel('Key translation', { exact: true }).fill('Surface')
  await observation.getByLabel('Value translation', { exact: true }).fill('Rough surface')
  const beforeObservationSave = groupRequests.length
  await save.click()
  // The observation became its own point observation relation anchored on
  // the node.
  await expect.poll(() => groupRequests.length).toBe(beforeObservationSave + 1, {timeout: 5000})
  const observationSave = groupRequests.at(-1)
  assert.deepEqual(observationSave.tags, [{ key: 'surface', value: 'rough_surface' }])
  assert.deepEqual(observationSave.members.map(member => member.id), [nodes.at(-1).id])
  assert.equal(observationSave.translationLocale, 'en')
  assert.deepEqual(observationSave.translations, [{
    key: 'surface', value: 'rough_surface', keyTranslation: 'Surface', valueTranslation: 'Rough surface',
    previousKeyTranslation: '', previousValueTranslation: '',
  }])
  await expect(save).not.toHaveClass(/p-button-loading/)
  await expect(observation.getByRole('textbox', { name: 'Value', exact: true })).toHaveValue('rough_surface')
  await observation.getByRole('textbox', { name: 'Key', exact: true }).fill('test_surface')
  await observation.getByRole('textbox', { name: 'Value', exact: true }).fill('rough')
  await observation.getByRole('textbox', { name: 'Value', exact: true }).fill('   ')
  await save.click()
  await expect(page.getByRole('alert')).toContainText('Key and value required.')
  await observation.getByRole('textbox', { name: 'Value', exact: true }).fill('rough')
  await page.getByRole('button', { name: 'Add tag', exact: true }).click()
  await save.click()
  await expect(page.getByRole('alert')).toContainText('Key and value required.')
  await page.locator('.tag-row').last().getByRole('button', { name: 'Remove tag', exact: true }).click()
  const layout = await observation.evaluate(row => {
    const inputs = row.querySelectorAll('input')
    return [...inputs].map(input => ({ y: input.getBoundingClientRect().y, font: parseFloat(getComputedStyle(input).fontSize) }))
  })
  assert.ok(layout[1].y > layout[0].y && layout[3].y > layout[2].y, 'raw fields sit below translations')
  assert.ok(layout[1].font < layout[0].font && layout[3].font < layout[2].font, 'raw fields use smaller type')
  await observation.scrollIntoViewIfNeeded()
  await page.screenshot({ path: '/tmp/map-observation-translations.png' })
  const observationRelationId = groups.at(-1).id
  const beforeUpdateSave = groupRequests.length
  await save.click()
  // Editing the observation saves its own relation exactly once.
  await expect.poll(() => groupRequests.length).toBe(beforeUpdateSave + 1)
  const observationUpdate = groupRequests.at(-1)
  assert.equal(observationUpdate.id, observationRelationId)
  assert.deepEqual(observationUpdate.tags, [{ key: 'test_surface', value: 'rough' }])
  await closeEditor()

  // A point observation drafted in creation mode anchors on the single
  // placed node as a one-member relation.
  await add.click()
  await page.mouse.click(455, 345)
  await accept.click()
  await selectObservation('surface', 'Center', 'material', 'asphalt')
  const pointGroupCount = groupRequests.length
  await submitObservation()
  await expect(abort).toHaveCount(0)
  await expect(drawer).toBeVisible()
  assert.equal(groupRequests.length, pointGroupCount + 1, 'the point observation is its own relation')
  const pointObservation = groupRequests.at(-1)
  assert.deepEqual(pointObservation.tags, [{ key: 'surface.center.material', value: 'asphalt' }])
  assert.deepEqual(pointObservation.members.map(member => member.id), [nodes.at(-1).id])
  await closeEditor()

  // Clicking a feature places a child of that feature; its parent name
  // shows in the headline breadcrumb.
  await add.click()
  await page.mouse.click(644, 400)
  await accept.click()
  await expect(page.locator('.p-drawer-header')).toContainText('Fixture point')
  await save.click()
  await expect(abort).toHaveCount(0)
  await expect(drawer).toBeVisible()
  assert.equal(nodeRequests.at(-1).parent.providerNodeId, 'n-fixture')
  await closeEditor()

  // A failed save keeps the placed nodes; retry re-sends without duplicating.
  failNext = true
  const batchStartGroupCount = groupRequests.length
  const batchStartNodeCount = nodes.length
  await add.click()
  await page.mouse.click(400, 300)
  await page.mouse.click(430, 320)
  await accept.click()
  await expect(save).toBeEnabled()
  await save.click()
  await expect(page.getByRole('alert')).toContainText('Could not save')
  const failed = nodeRequests.at(-1)
  const failedCount = nodeRequests.length
  await expect(add).toHaveAttribute('aria-pressed', 'true')
  await page.getByRole('button', { name: 'Retry', exact: true }).click()
  // No observations were drafted, so the batch still becomes its relation:
  // the nodes stay connected and the relation editor opens for them.
  await expect(abort).toHaveCount(0)
  await expect(drawer).toBeVisible()
  await expect.poll(() => nodeRequests.length, { message: 'retry re-sends the failed node and saves the remaining one' }).toBe(failedCount + 2)
  assert.deepEqual(nodeRequests[failedCount], failed, 'retry sends the same node')
  assert.equal(nodes.length, batchStartNodeCount + 2, 'retry does not duplicate the committed creation')
  assert.equal(groupRequests.length, batchStartGroupCount + 1, 'a batch without observations still creates its relation')
  assert.deepEqual(groupRequests.at(-1).members.map(member => member.id), nodes.slice(batchStartNodeCount).map(node => node.id))
  nodes.length = 0
  groups.length = 0
  await page.reload()
  await ready()

  // Empty-map placements remain parentless; a later feature click keeps
  // its own OSM parent instead of inheriting the first custom point.
  await add.click()
  await page.mouse.click(350, 280)
  await page.mouse.click(380, 300)
  await page.mouse.click(644, 400)
  await accept.click()
  const customBatchStart = nodeRequests.length
  await save.click()
  await expect(abort).toHaveCount(0)
  await expect(drawer).toBeVisible()
  // A batch without observations still connects its nodes as a relation.
  const customBatch = nodeRequests.slice(customBatchStart)
  assert.deepEqual(customBatch.map(node => node.parent), [undefined, undefined, { providerNodeId: 'n-fixture', latitude: center.lat, longitude: center.lng }])
  assert.deepEqual(groupRequests.at(-1).members.map(member => member.id), nodes.slice(-customBatch.length).map(node => node.id))
  await closeEditor()

  nodes.length = 0
  groups.length = 0
  await page.reload()
  await ready()

  // Starting on an OSM feature does not assign that parent to later
  // placements on empty map space.
  await add.click()
  await page.mouse.click(644, 400)
  await page.mouse.click(400, 280)
  await page.mouse.click(430, 300)
  await accept.click()
  const osmBatchStart = nodeRequests.length
  await save.click()
  await expect(abort).toHaveCount(0)
  await expect(drawer).toBeVisible()
  const osmBatch = nodeRequests.slice(osmBatchStart)
  assert.equal(osmBatch.length, 3)
  assert.equal(osmBatch[0].parent.providerNodeId, 'n-fixture')
  assert.equal(osmBatch[1].parent, undefined)
  assert.equal(osmBatch[2].parent, undefined)
  assert.deepEqual(groupRequests.at(-1).members.map(member => member.id), nodes.slice(-osmBatch.length).map(node => node.id))
  await closeEditor()
  await page.screenshot({ path: '/tmp/map-edit-mode.png' })
  // A relation spans two streets. Each point retains the street it hit;
  // repeated parents are displayed once.
  await add.click()
  const streetPoints = [[54.797, 9.43], [54.797, 9.44], [54.793, 9.43], [54.793, 9.44]]
  for (const [lat, lng] of streetPoints) {
    const point = pixel(lat, lng)
    await page.mouse.click(point.x, point.y)
  }
  await expect(accept).toBeEnabled()
  // The headline breadcrumb shows the parent names once the panel opens.
  await accept.click()
  await expect(save).toBeEnabled()
  await expect(page.locator('.p-drawer-header')).toContainText('Street Alpha, Street Beta')
  await selectObservation('surface', 'Center', 'material', 'gravel')
  const crossStreetStart = nodeRequests.length
  await submitObservation()
  await expect(abort).toHaveCount(0)
  const crossStreetRequests = nodeRequests.slice(crossStreetStart)
  assert.deepEqual(crossStreetRequests.map(node => node.parent.providerNodeId), ['w-street-a', 'w-street-a', 'w-street-b', 'w-street-b'])
  // The relation's parents sit in the headline breadcrumb, not a section.
  await expect(page.locator('.p-drawer-header')).toContainText('Street Alpha, Street Beta')
  const crossStreetGroup = groups.at(-1)
  assert.deepEqual(crossStreetGroup.tags, [{ key: 'surface.center.material', value: 'gravel' }])
  await closeEditor()
  await page.reload()
  await ready()
  // Clicking a relation member/following its relation uses the saved API
  // data: the relation editor opens with its members' parents.
  const memberPoint = pixel(streetPoints[0][0], streetPoints[0][1])
  await page.mouse.click(memberPoint.x, memberPoint.y)
  await expect(page.locator('.p-drawer')).toHaveCount(1)
  await expect(page.locator('.p-drawer-header')).toContainText('Street Alpha, Street Beta')
  assert.equal(crossStreetGroup.members.length, 4)
  await closeEditor()

  // A relation placed on a single OSM way always adopts the way's
  // direction: with the placements clicked in reverse (east first), the
  // created relation still runs west to east like Street Alpha. The points
  // sit on Street Alpha between the cross-street member markers.
  await add.click()
  const reversedStreetPoints = [[54.797, 9.4335], [54.797, 9.425]]
  for (const [lat, lng] of reversedStreetPoints) {
    const point = pixel(lat, lng)
    await page.mouse.click(point.x, point.y)
  }
  await accept.click()
  await selectObservation('sidewalk', 'Left', 'width', '< 1 m')
  const reversedStart = nodeRequests.length
  await submitObservation()
  await expect(abort).toHaveCount(0)
  const reversedBatch = nodeRequests.slice(reversedStart)
  assert.deepEqual(reversedBatch.map(node => node.parent.providerNodeId), ['w-street-a', 'w-street-a'])
  const savedById = new Map(nodes.map(node => [node.providerNodeId, node.id]))
  assert.deepEqual(groupRequests.at(-1).members.map(member => member.id), [
    savedById.get(reversedBatch[1].providerNodeId),
    savedById.get(reversedBatch[0].providerNodeId),
  ])
  await closeEditor()
  nodes.length = 0
  groups.length = 0
  await page.reload()
  await ready()

  // Creation and editing preserve wizard drafts as points are placed.
  // Check the bounded sheet and reachable actions on mobile.
  await page.setViewportSize({ width: 390, height: 844 })
  await page.reload()
  await ready()
  await add.click()
  await expect(drawer).toBeHidden()
  await page.mouse.click(150, 250)
  await expect(drawer).toBeHidden()
  await expect(accept).toBeVisible()
  await accept.click()
  await expect(drawer).toBeVisible()
  await expect(typeHeading).toBeVisible()
  await selectObservation('surface', 'Center', 'material', 'asphalt')
  const condition = wizard.getByRole('combobox', { name: 'condition', exact: true })
  await condition.click()
  await page.getByRole('option', { name: 'smooth', exact: true }).click()
  // A further placement through the map strip above the open panel.
  await page.mouse.click(180, 150)
  await expect(wizard.getByRole('combobox', { name: 'material', exact: true })).toContainText('asphalt')
  const wizardSubmit = wizard.getByRole('button', { name: 'Add observation', exact: true })
  await expect(wizardSubmit).toBeEnabled()
  await page.waitForTimeout(500)
  const mobileBounds = await drawer.boundingBox()
  const saveBounds = await wizardSubmit.boundingBox()
  assert.ok(mobileBounds.y >= 150 && mobileBounds.height >= 620 && mobileBounds.width <= 390, 'mobile panel covers at least 75% of the screen')
  assert.ok(saveBounds.y >= mobileBounds.y && saveBounds.y + saveBounds.height <= 844, 'save remains reachable while content scrolls')
  await drawer.scrollIntoViewIfNeeded()
  await page.screenshot({ path: '/tmp/map-bottom-editor-mobile.png' })
  // The first attribute saves, the second fails, and retry keeps both values.
  failObservationKey = 'surface.center.condition'
  await wizardSubmit.click()
  await expect(drawer.getByRole('alert')).toBeVisible()
  await expect(condition).toContainText('smooth')
  assert.equal(groups.length, 1)
  const savedMaterialId = groups[0].id
  failObservationKey = undefined
  const pointsAfterError = nodeRequests.length
  await wizard.getByRole('button', { name: 'Retry', exact: true }).click()
  await expect(wizard).toHaveCount(0)
  await expect(abort).toHaveCount(0)
  assert.equal(nodeRequests.length, pointsAfterError, 'retry reuses the already saved points')
  assert.equal(groupRequests.at(-2).id, savedMaterialId, 'retry reuses the already saved observation')
  assert.equal(groups.length, 2, 'each selected attribute creates one observation')
  assert.deepEqual(groups.flatMap(group => group.tags), [
    { key: 'surface.center.material', value: 'asphalt' },
    { key: 'surface.center.condition', value: 'smooth' },
  ])
  assert.deepEqual(groupRequests.at(-1).members.map(member => member.id), nodes.slice(-2).map(node => node.id))
  await closeEditor()

  // The visible drawing and wizard actions follow the saved language.
  await page.getByRole('button', { name: 'Profile', exact: true }).click()
  await page.locator('#setting-locale').click()
  await page.getByRole('option', { name: 'German', exact: true }).click()
  await page.getByRole('button', { name: 'Zurück', exact: true }).click()
  await expect(page.locator('.leaflet-overlay-pane canvas')).toBeVisible()
  await page.getByRole('button', { name: 'Knoten hinzufügen', exact: true }).click()
  await page.mouse.click(150, 250)
  const drawControls = page.locator('.draw-controls')
  const germanConfirm = drawControls.getByRole('button', { name: 'Übernehmen', exact: true })
  await expect(drawControls.getByRole('button', { name: 'Abbrechen', exact: true })).toHaveText('Abbrechen')
  await expect(germanConfirm).toHaveText('Übernehmen')
  await germanConfirm.click()
  const germanBack = wizard.getByRole('button', { name: 'Zurück', exact: true })
  const germanClose = drawer.getByRole('button', { name: 'Bedienfeld schließen', exact: true })
  await expect(germanBack).toHaveText('Zurück')
  await expect(germanClose).toHaveText('')
  await expect(drawer.getByRole('button', { name: 'Speichern', exact: true })).toHaveText('Speichern')
  await wizard.getByRole('button', { name: 'sidewalk', exact: true }).click()
  await germanClose.click()
  await expect(drawer).toBeHidden()
  await expect(page.getByRole('button', { name: 'Knoten hinzufügen', exact: true })).toHaveAttribute('aria-pressed', 'false')

  console.log('PASS: drawing step with accept/cancel before the observation panel, auto-opened wizard without name or free tag fields, range and point observation relations, drafts preserved across placements, cancel, escape, per-node OSM/custom parents, cross-street relations, parent labels after reload, way direction, retry, mobile layout, localized action labels')
} finally {
  await browser.close()
}
