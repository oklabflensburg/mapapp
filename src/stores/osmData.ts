import { computed, ref, shallowRef } from 'vue'
import { defineStore } from 'pinia'
import { loadOsmData, type OsmData } from '../map/osmData'

// Share the same raw feature/tag index between the map and node editors.
export const useOsmDataStore = defineStore('osmData', () => {
  const data = shallowRef<OsmData>()
  const loading = ref(false)
  const loadFailed = ref(false)
  const tagsById = computed(() => data.value?.tagsById)
  // Line features by id, the direction carriers for parent-direction
  // inheritance (see src/lib/parentDirection.ts); points and areas are
  // excluded because they carry no direction.
  const lineStringById = computed(() => {
    const lines = new Map<string, [number, number][]>()
    for (const indexed of data.value?.features ?? []) {
      const id = indexed.feature.id
      if (id !== undefined && id !== null && indexed.feature.geometry.type === 'LineString') {
        lines.set(String(id), indexed.feature.geometry.coordinates as [number, number][])
      }
    }
    return lines
  })
  // Line feature ids by endpoint coordinate ("lon,lat"): the junction pool
  // the street chaining walks through when it bridges parent ways over
  // sections without placed members (see chainStreetWays).
  const lineWaysByEndpoint = computed(() => {
    const byEndpoint = new Map<string, string[]>()
    for (const indexed of data.value?.features ?? []) {
      const id = indexed.feature.id
      if (id === undefined || id === null || indexed.feature.geometry.type !== 'LineString') {
        continue
      }
      const coordinates = indexed.feature.geometry.coordinates as [number, number][]
      for (const endpoint of [coordinates[0], coordinates[coordinates.length - 1]]) {
        if (endpoint === undefined) {
          continue
        }
        const key = `${endpoint[0]},${endpoint[1]}`
        const ways = byEndpoint.get(key)
        if (ways === undefined) {
          byEndpoint.set(key, [String(id)])
        } else if (!ways.includes(String(id))) {
          ways.push(String(id))
        }
      }
    }
    return byEndpoint
  })
  let request: Promise<OsmData | undefined> | undefined

  function load(): Promise<OsmData | undefined> {
    request ??= (async () => {
      loading.value = true
      try {
        data.value = await loadOsmData()
        loadFailed.value = data.value === undefined
        return data.value
      } finally {
        loading.value = false
      }
    })()
    return request
  }

  return { data, tagsById, lineStringById, lineWaysByEndpoint, loading, loadFailed, load }
})
