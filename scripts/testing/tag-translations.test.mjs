import { test } from 'node:test'
import assert from 'node:assert/strict'
import { createPinia, setActivePinia } from 'pinia'
import { useTagKeyLabelsStore } from '../../src/stores/tagKeyLabels.ts'
import i18n from '../../src/i18n/index.ts'

test('labels preserve contextual raw values and fall back safely', async () => {
  setActivePinia(createPinia())
  const originalFetch = globalThis.fetch
  globalThis.fetch = async () => ({ ok: true, json: async () => ({
    labels: {
      wheelchair: 'Rollstuhlzugänglichkeit',
      empty_key: '',
      kerb: 'Bordsteinkante',
      left: 'links',
      right: 'rechts',
      height: 'Höhe',
    },
    values: {
      '["wheelchair","yes"]': 'Ja',
      '["height","0"]': 'keine Kante',
    },
  }) })
  const previousLocale = i18n.global.locale.value
  i18n.global.locale.value = 'de'
  try {
    const store = useTagKeyLabelsStore()
    await store.load('de')
    assert.equal(store.label('wheelchair'), 'Rollstuhlzugänglichkeit')
    assert.equal(store.label('empty_key'), 'empty key')
    assert.equal(store.label('unknown_key'), 'unknown key')
    assert.equal(store.label('__proto__'), '  proto  ')
    // yes and no are auto-translated through vue-i18n in the active locale.
    assert.equal(store.valueLabel('wheelchair', 'yes'), 'Ja')
    assert.equal(store.valueLabel('name', 'yes'), 'Ja')
    assert.equal(store.valueLabel('name', 'my_place & <name>'), 'my_place & <name>')
    // Structured keys compose one label from reusable part entries.
    assert.equal(store.label('kerb.left.height'), 'Bordsteinkante links Höhe')
    assert.equal(store.label('kerb.right.height'), 'Bordsteinkante rechts Höhe')
    // Missing parts fall back per part, never to the raw dotted key.
    assert.equal(store.label('sidewalk.center.width'), 'sidewalk center width')
    // Structured values share the aspect entry across sides.
    assert.equal(store.valueLabel('kerb.left.height', '0'), 'keine Kante')
    assert.equal(store.valueLabel('kerb.right.height', '0'), 'keine Kante')
    assert.equal(store.valueLabel('kerb.left.height', '15'), '15')
  } finally {
    i18n.global.locale.value = previousLocale
    globalThis.fetch = originalFetch
  }
})

test('a slow old locale response cannot replace the active language', async () => {
  setActivePinia(createPinia())
  const originalFetch = globalThis.fetch
  let finishGerman
  let germanStarted
  const started = new Promise(resolve => { germanStarted = resolve })
  globalThis.fetch = async (url) => ({ ok: true, json: async () => {
    if (url.endsWith('/de')) {
      germanStarted()
      return new Promise(resolve => { finishGerman = resolve })
    }
    return { labels: { wheelchair: 'Wheelchair access' }, values: { '["wheelchair","yes"]': 'Yes' } }
  } })
  try {
    const store = useTagKeyLabelsStore()
    const german = store.load('de')
    await started
    await store.load('en')
    finishGerman({ labels: { wheelchair: 'Rollstuhlzugänglichkeit' }, values: { '["wheelchair","yes"]': 'Ja' } })
    await german
    assert.equal(store.label('wheelchair'), 'Wheelchair access')
    assert.equal(store.valueLabel('wheelchair', 'yes'), 'Yes')
  } finally {
    globalThis.fetch = originalFetch
  }
})
