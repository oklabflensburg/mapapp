<script setup lang="ts">
import { computed, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Select from 'primevue/select'
import { useAuthStore } from '../stores/auth'
import { useTagKeyLabelsStore } from '../stores/tagKeyLabels'
import {
  useSettingsStore,
  type AppLocale,
  type TagPriority,
} from '../stores/settings'

const { t } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const settings = useSettingsStore()
const tagKeyLabels = useTagKeyLabelsStore()

// ROLE_EDITOR -> editor, for a readable roles list on the account card.
const roleNames = computed(() =>
  (auth.user?.roles ?? []).map((role) => role.replace(/^ROLE_/, '').toLowerCase()),
)

const localeOptions = computed(() => [
  { value: 'en' as AppLocale, label: t('profile.settings.language.en') },
  { value: 'de' as AppLocale, label: t('profile.settings.language.de') },
])

const tagPriorityOptions = computed(() =>
  (['neutral', 'avoid', 'try_to_avoid', 'prefer', 'strongly_prefer'] as TagPriority[]).map(
    (value) => ({ value, label: t(`profile.tagPriorities.levels.${value}`) }),
  ),
)

// The selectable values of an aspect preference, e.g. the width thresholds;
// shown as a second select only when there is a real choice to make.
const valueOptions = (tag: string) => settings.preferenceValueOptions[tag] ?? []

function back(): void {
  router.push({ name: 'home' })
}

// The server-stored priorities win over the localStorage fallback once the
// session is known; covers both direct visits and logins from another page.
onMounted(() => {
  void settings.loadRoutePreferenceTags()
  if (auth.user) {
    void settings.loadTagPriorities()
  }
})
</script>

<template>
  <main class="profile">
    <header class="profile-header">
      <Button
        :label="t('profile.back')"
        icon="pi pi-arrow-left"
        text
        severity="secondary"
        @click="back"
      />
      <h1 class="profile-title">{{ t('profile.title') }}</h1>
    </header>

    <section class="card" :aria-label="t('profile.account')">
      <h2 class="card-title">{{ t('profile.account') }}</h2>
      <template v-if="auth.user">
        <dl class="account-list">
          <div class="account-row">
            <dt>{{ t('profile.name') }}</dt>
            <dd>{{ auth.user.name }}</dd>
          </div>
          <div class="account-row">
            <dt>{{ t('profile.email') }}</dt>
            <dd>{{ auth.user.email }}</dd>
          </div>
          <div class="account-row">
            <dt>{{ t('profile.roles') }}</dt>
            <dd>{{ roleNames.join(', ') }}</dd>
          </div>
        </dl>
      </template>
      <p v-else class="hint">{{ t('profile.loginRequired') }}</p>
    </section>

    <section class="card" :aria-label="t('profile.settings.title')">
      <h2 class="card-title">{{ t('profile.settings.title') }}</h2>

      <div class="setting">
        <label for="setting-locale">{{ t('profile.settings.language.label') }}</label>
        <p class="hint">{{ t('profile.settings.language.hint') }}</p>
        <Select
          id="setting-locale"
          :model-value="settings.locale"
          :options="localeOptions"
          option-label="label"
          option-value="value"
          @update:model-value="settings.setLocale($event as AppLocale)"
        />
      </div>
    </section>

    <section class="card" :aria-label="t('profile.tagPriorities.title')">
      <h2 class="card-title">{{ t('profile.tagPriorities.title') }}</h2>
      <p class="hint">{{ t('profile.tagPriorities.hint') }}</p>

      <!-- Label, value choice and level share one row: the value select is
           the "breiter als 80 cm" kind of choice, the level select the
           meiden/bevorzugen one. -->
      <div v-for="tag in settings.prioritizableTags" :key="tag" class="setting setting-row">
        <label :for="`setting-tag-priority-${tag}`">{{ tagKeyLabels.labels[tag] ?? settings.preferenceLabels[tag] ?? tagKeyLabels.label(tag) }}</label>
        <!-- Until a value is picked, the preference matches all its
             configured values (see StreetPartAspects::routingAreas). -->
        <Select
          v-if="valueOptions(tag).length > 1"
          size="small"
          :model-value="settings.preferenceValues[tag]"
          :options="valueOptions(tag)"
          option-label="label"
          option-value="value"
          :placeholder="t('profile.tagPriorities.allValues')"
          :aria-label="t('profile.tagPriorities.valueLabel')"
          @update:model-value="settings.setPreferenceValue(tag, $event as string)"
        />
        <Select
          :id="`setting-tag-priority-${tag}`"
          size="small"
          :model-value="settings.tagPriorities[tag] ?? 'neutral'"
          :options="tagPriorityOptions"
          option-label="label"
          option-value="value"
          @update:model-value="settings.setTagPriority(tag, $event as TagPriority)"
        />
      </div>

      <p v-if="settings.preferenceTagsFailed" role="alert" class="hint">
        {{ t('profile.tagPriorities.loadFailed') }}
      </p>
    </section>
  </main>
</template>

<style scoped>
/* Mobile-first scrollable page; the map stays on the home route. */
.profile {
  min-height: 100vh;
  min-height: 100dvh;
  padding:
    calc(0.5rem + env(safe-area-inset-top))
    calc(0.5rem + env(safe-area-inset-right))
    calc(0.5rem + env(safe-area-inset-bottom))
    calc(0.5rem + env(safe-area-inset-left));
  max-width: 32rem;
  margin: 0 auto;
  box-sizing: border-box;
}

.profile-header {
  display: flex;
  align-items: center;
  gap: 0.25rem;
  margin-bottom: 0.75rem;
}

.profile-title {
  margin: 0;
  font-size: 1.125rem;
}

.card {
  margin-bottom: 0.75rem;
  padding: 0.75rem;
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
  background: var(--p-content-background);
}

.card-title {
  margin: 0 0 0.5rem;
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--p-text-muted-color);
}

.account-list {
  margin: 0;
}

.account-row {
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
  padding: 0.375rem 0;
  border-bottom: 1px solid var(--p-content-border-color);
  font-size: 0.875rem;
  overflow-wrap: anywhere;
}

.account-row:last-child {
  border-bottom: none;
}

.account-row dt {
  font-weight: 600;
  color: var(--p-text-muted-color);
}

.account-row dd {
  margin: 0;
}

.setting {
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
  padding: 0.375rem 0;
}

.setting + .setting {
  margin-top: 0.375rem;
}

.setting label {
  font-size: 0.875rem;
  font-weight: 600;
}

/* Label, value choice and level share one row instead of stacking; the
   compact (small) selects stay at one line of text high, shrink instead of
   wrapping and truncate their text when narrow. */
.setting-row {
  display: flex;
  flex-direction: row; /* .setting is a column; the row overrides it. */
  align-items: center;
  gap: 0.5rem;
}

.setting-row > label {
  flex: 0 1 auto;
  margin-right: auto;
}

.setting.setting-row .p-select {
  flex: 1 1 5.5rem;
  width: auto;
  min-width: 0;
}

.setting-row :deep(.p-select-label) {
  padding-block: 0.25rem;
}

.setting .p-select {
  width: min(100%, 16rem);
}

.setting .p-select {
  width: min(100%, 16rem);
}

.hint {
  margin: 0;
  font-size: 0.8rem;
  color: var(--p-text-muted-color);
}
</style>
