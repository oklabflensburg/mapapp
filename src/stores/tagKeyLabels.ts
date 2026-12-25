import { ref } from 'vue'
import { defineStore } from 'pinia'
import type { AppLocale } from './settings'
import i18n from '../i18n/index.ts'
import { parseAspectKey } from '../lib/crossSection.ts'

// Last-resort display version of a raw tag key. Keep in sync with
// TagKeyLabeler::prettify (backend) — unknown keys never render with
// underscores.
export function prettifyTagKey(key: string): string {
  return key.replaceAll('_', ' ')
}

// Catalog unit name of a value in its key's context. Values of structured
// cross-section keys (kerb.left.height) are contextual on the aspect part
// alone, so every side/variant shares one entry. Keep in sync with
// TagTranslationCatalog::valueId (backend).
export function tagValueId(key: string, value: string): string {
  return JSON.stringify([parseAspectKey(key)?.aspect ?? key, value])
}

// File-backed key and contextual value labels, shared with EasyAdmin.
// Raw tag identifiers stay outside vue-i18n's message path syntax.
export const useTagKeyLabelsStore = defineStore('tagKeyLabels', () => {
  const labels = ref<Record<string, string>>({})
  const values = ref<Record<string, string>>({})
  let loadedFor: AppLocale | null = null
  let requestSeq = 0

  // Replaces the map with the backend labels for the locale; a failed
  // request leaves fallback labels, and every lookup falls back to the
  // prettified key anyway. A newer call (locale switch) supersedes an
  // in-flight one, so a slow old response never overwrites fresh labels.
  async function load(locale: AppLocale, force = false): Promise<void> {
    if (!force && loadedFor === locale) {
      return
    }
    const seq = ++requestSeq
    loadedFor = null
    labels.value = {}
    values.value = {}
    try {
      const response = await fetch(`/api/i18n/tag-keys/${locale}`)
      if (!response.ok || seq !== requestSeq) {
        return
      }
      const data = (await response.json()) as { labels?: unknown; values?: unknown }
      if (seq !== requestSeq) return
      if (typeof data.labels === 'object' && data.labels !== null) {
        labels.value = Object.fromEntries(
          Object.entries(data.labels).filter(
            (entry): entry is [string, string] => typeof entry[1] === 'string' && entry[1] !== '',
          ),
        )
        if (typeof data.values === 'object' && data.values !== null) {
          values.value = Object.fromEntries(
            Object.entries(data.values).filter(
              (entry): entry is [string, string] => typeof entry[1] === 'string' && entry[1] !== '',
            ),
          )
        }
        loadedFor = locale
      }
    } catch (error) {
      console.warn('Failed to load tag key labels', error)
    }
  }

  function label(key: string): string {
    // Structured cross-section keys (kerb.left.height, whole-way
    // incline.gradient) have no entry of their own: their label composes
    // from the reusable part entries (kerb, left, height — a whole-way
    // key has no side), mirroring TagKeyLabeler::label (backend).
    const parts = parseAspectKey(key)
    if (parts) {
      return [parts.type, parts.side, ...parts.aspect.split('.')]
        .filter(part => part !== undefined)
        .map(part => Object.hasOwn(labels.value, part) ? labels.value[part]! : prettifyTagKey(part))
        .join(' ')
    }
    return Object.hasOwn(labels.value, key) ? labels.value[key]! : prettifyTagKey(key)
  }

  // Label of a catalog attribute key, which may be a dotted aspect path
  // (kerb.height): it composes per segment like a structured key's parts.
  function aspectLabel(key: string): string {
    return key.split('.')
      .map(part => Object.hasOwn(labels.value, part) ? labels.value[part]! : prettifyTagKey(part))
      .join(' ')
  }

  function valueLabel(key: string, value: string): string {
    if (value === 'yes' || value === 'no') return i18n.global.t(`tagValues.${value}`)
    const id = tagValueId(key, value)
    if (Object.hasOwn(values.value, id)) return values.value[id]!
    return value
  }

  return { labels, values, load, label, aspectLabel, valueLabel }
})
