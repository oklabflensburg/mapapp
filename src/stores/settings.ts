import { ref } from 'vue'
import { defineStore } from 'pinia'
import i18n from '../i18n/index.ts'
import { useAuthStore } from './auth'

export type AppLocale = 'en' | 'de'
// How strongly a user wants routing to favor or disfavor a tag. Neutral is
// the implicit default when the user has not picked a level yet.
export type TagPriority = 'neutral' | 'avoid' | 'try_to_avoid' | 'prefer' | 'strongly_prefer'

const LOCALE_KEY = 'accessapp.settings.locale'
const TAG_PRIORITIES_KEY = 'accessapp.settings.tagPriorities'
const PREFERENCE_VALUES_KEY = 'accessapp.settings.preferenceValues'

const TAG_PRIORITY_LEVELS: readonly TagPriority[] = [
  'neutral',
  'avoid',
  'try_to_avoid',
  'prefer',
  'strongly_prefer',
]

function readStored<T extends string>(key: string, fallback: T, allowed: readonly T[]): T {
  try {
    const value = localStorage.getItem(key) as T | null
    return value !== null && allowed.includes(value) ? value : fallback
  } catch {
    return fallback
  }
}

function writeStored(key: string, value: string): void {
  try {
    localStorage.setItem(key, value)
  } catch {
    // Storage may be unavailable (private mode, quota); settings then only
    // last for the current session.
  }
}

// Accepts only known levels, on any tag key; everything else is dropped.
// The tag keys themselves come from the backend, so they are not restricted
// here. Used for both the localStorage fallback and the backend response.
function normalizeTagPriorities(input: unknown): Record<string, TagPriority> {
  const priorities: Record<string, TagPriority> = {}
  if (typeof input !== 'object' || input === null) {
    return priorities
  }
  for (const [tag, value] of Object.entries(input)) {
    if (typeof value === 'string' && TAG_PRIORITY_LEVELS.includes(value as TagPriority)) {
      priorities[tag] = value as TagPriority
    }
  }
  return priorities
}

function readStoredTagPriorities(): Record<string, TagPriority> {
  try {
    return normalizeTagPriorities(JSON.parse(localStorage.getItem(TAG_PRIORITIES_KEY) ?? '{}'))
  } catch {
    return {}
  }
}

// The value a user selected for an aspect preference, as a tag => value
// map; only strings are kept, everything else is dropped. The value tokens
// come from the backend, so they are not restricted here.
function normalizePreferenceValues(input: unknown): Record<string, string> {
  const values: Record<string, string> = {}
  if (typeof input !== 'object' || input === null) {
    return values
  }
  for (const [tag, value] of Object.entries(input)) {
    if (typeof value === 'string' && value !== '') {
      values[tag] = value
    }
  }
  return values
}

function readStoredPreferenceValues(): Record<string, string> {
  try {
    return normalizePreferenceValues(JSON.parse(localStorage.getItem(PREFERENCE_VALUES_KEY) ?? '{}'))
  } catch {
    return {}
  }
}

// Client-side settings from the profile page. They are persisted in
// localStorage; tag priorities are additionally stored per user on the
// backend when logged in. The tags offered as route preferences are managed
// by admins in the backend and loaded from there.

export const useSettingsStore = defineStore('settings', () => {
  const locale = ref<AppLocale>(readStored(LOCALE_KEY, 'en', ['en', 'de']))
  const prioritizableTags = ref<string[]>([])
  const preferenceLabels = ref<Record<string, string>>({})
  // The selectable values per aspect preference, as tag => {value, label}
  // entries in the backend's order (thresholds ascending).
  const preferenceValueOptions = ref<Record<string, { value: string; label: string }[]>>({})
  // Set when the backend list could not be fetched, e.g. because the
  // aspect catalog is invalid; the profile page shows an error for it.
  const preferenceTagsFailed = ref(false)
  const tagPriorities = ref<Record<string, TagPriority>>(readStoredTagPriorities())
  const preferenceValues = ref<Record<string, string>>(readStoredPreferenceValues())

  // Apply the persisted locale on startup, before the first render.
  i18n.global.locale.value = locale.value

  function setLocale(value: AppLocale): void {
    locale.value = value
    i18n.global.locale.value = value
    writeStored(LOCALE_KEY, value)
  }

  function applyTagPriorities(priorities: Record<string, TagPriority>): void {
    tagPriorities.value = priorities
    writeStored(TAG_PRIORITIES_KEY, JSON.stringify(priorities))
  }

  function applyPreferenceValues(values: Record<string, string>): void {
    preferenceValues.value = values
    writeStored(PREFERENCE_VALUES_KEY, JSON.stringify(values))
  }

  // Replaces the tags offered as route preferences with the ones an admin
  // exposed in the backend. A failed request keeps the current list and
  // raises preferenceTagsFailed so the profile page can show an error.
  async function loadRoutePreferenceTags(): Promise<void> {
    preferenceTagsFailed.value = false
    try {
      const response = await fetch('/api/route-preference-tags')
      if (!response.ok) {
        preferenceTagsFailed.value = true
        return
      }
      const data = (await response.json()) as {
        tags?: unknown
        labels?: Record<string, string>
        valueOptions?: Record<string, { value: string; label: string }[]>
      }
      if (Array.isArray(data.tags) && data.tags.every((tag) => typeof tag === 'string')) {
        prioritizableTags.value = data.tags as string[]
        preferenceLabels.value = data.labels ?? {}
        preferenceValueOptions.value = data.valueOptions ?? {}
      } else {
        preferenceTagsFailed.value = true
      }
    } catch (error) {
      preferenceTagsFailed.value = true
      console.warn('Failed to load route preference tags', error)
    }
  }

  // Replaces the local tag priorities (and selected aspect values) with the
  // ones stored for the logged-in user; a failed request keeps the
  // localStorage fallback.
  async function loadTagPriorities(): Promise<void> {
    try {
      const response = await fetch('/api/tag-priorities')
      if (!response.ok) {
        return
      }
      const data = (await response.json()) as { priorities?: unknown; values?: unknown }
      applyTagPriorities(normalizeTagPriorities(data.priorities))
      applyPreferenceValues(normalizePreferenceValues(data.values))
    } catch (error) {
      console.warn('Failed to load tag priorities', error)
    }
  }

  // Sends the current priorities and selected values; a failed request is
  // logged, the local state keeps the selection so it is retried on the
  // next save.
  function persistTagPriorities(): void {
    if (!useAuthStore().user) {
      return
    }
    void fetch('/api/tag-priorities', {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ priorities: tagPriorities.value, values: preferenceValues.value }),
    }).catch((error) => console.warn('Failed to save tag priorities', error))
  }

  function setTagPriority(tag: string, value: TagPriority): void {
    applyTagPriorities({ ...tagPriorities.value, [tag]: value })

    // Persist the priorities for the logged-in user; anonymous visitors
    // keep the localStorage-only behavior.
    persistTagPriorities()
  }

  // Sets the value the user selected for an aspect preference, e.g. ">100"
  // for a width threshold. Anonymous visitors keep the localStorage-only
  // behavior like the priorities.
  function setPreferenceValue(tag: string, value: string): void {
    applyPreferenceValues({ ...preferenceValues.value, [tag]: value })
    persistTagPriorities()
  }

  return {
    locale,
    prioritizableTags,
    preferenceLabels,
    preferenceValueOptions,
    preferenceTagsFailed,
    tagPriorities,
    preferenceValues,
    setLocale,
    setTagPriority,
    setPreferenceValue,
    loadRoutePreferenceTags,
    loadTagPriorities,
  }
})
