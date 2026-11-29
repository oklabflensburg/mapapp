<script setup lang="ts">
import { computed, ref, useId, useTemplateRef, watch, type ComponentPublicInstance } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Select from 'primevue/select'
import { useEditingCatalogStore } from '../stores/editingCatalog'
import { isAspectRowEditable, SIDES, type AspectSide, type AspectRow, type ObservationWizardStep } from '../lib/crossSection'
import { useTagKeyLabelsStore } from '../stores/tagKeyLabels'
const rows = defineModel<AspectRow[]>({ required: true })
const wizardStep = defineModel<ObservationWizardStep>('step', { required: true })
const props = defineProps<{
  readonly?: boolean
  autoOpenWizard?: boolean
}>()
const catalog = useEditingCatalogStore()
const labels = useTagKeyLabelsStore()
const { t } = useI18n()
const types = computed(() => catalog.aspectTypes)
const typeOptions = computed(() => types.value.map(type => ({ ...type, label: labels.label(type.name) })))
const sideOptions = computed(() => SIDES.map(side => ({
  side,
  label: t(`crossSection.sides.${side}`),
})))
// Approved aspects show as tag info in the panel, not as locked selects; a
// row without any editable content left is not rendered at all.
const visibleRows = computed(() => rows.value
  .map((row, index) => ({ row, index }))
  .filter(({ row }) => isAspectRowEditable(row, types.value)))
// Review shows the values already entered. The wizard offers other attributes.
function editableAttributes(row: AspectRow) {
  return (types.value.find(type => type.name === row.type)?.attributes ?? [])
    .filter(({ key }) => Object.hasOwn(row.values, key) && !row.approvedKeys.includes(key))
}
const unavailable = computed(() => catalog.failed || catalog.loading)
function changeType(row: AspectRow, type: string): void {
  row.type = type
  const attributes = types.value.find(entry => entry.name === type)?.attributes ?? []
  row.values = Object.fromEntries(Object.entries(row.values).filter(([key, value]) =>
    attributes.some(attribute => attribute.key === key && attribute.values.includes(value))))
}
function remove(index: number): void {
  if (props.readonly || rows.value[index]?.approvedKeys.length) return
  rows.value.splice(index, 1)
}
function valueLabel(type: string, side: AspectSide, key: string, value: string): string {
  const rawKey = `${type}.${side}.${key}`
  const translated = labels.valueLabel(rawKey, value)
  if (translated !== value) return translated
  // Attribute translations are shared across every indexed observation.
  const attributeLabel = labels.valueLabel(key, value)
  if (attributeLabel !== value) return attributeLabel
  const attribute = types.value.find(entry => entry.name === type)?.attributes.find(attribute => attribute.key === key)
  return attribute?.labels?.[value] ?? value
}

const steps = ['type', 'side', 'details'] as const
const stepNumber = computed(() => wizardStep.value ? steps.indexOf(wizardStep.value) + 1 : 0)
const wizardId = useId()
const heading = useTemplateRef<HTMLElement>('stepHeading')
const addButton = useTemplateRef<ComponentPublicInstance>('addButton')
const draftType = ref('')
const draftSide = ref<AspectSide>('center')
const draftValues = ref(new Map<string, string>())
const openAttribute = ref<string>()

const draftTypeLabel = computed(() => typeOptions.value.find(option => option.name === draftType.value)?.label ?? draftType.value)
const matchingRows = computed(() => rows.value.filter(row => row.type === draftType.value && row.side === draftSide.value))
const draftAttributes = computed(() => {
  const attributes = types.value.find(type => type.name === draftType.value)?.attributes ?? []
  const approved = new Set(matchingRows.value.flatMap(row => row.approvedKeys))
  return attributes.filter(attribute => !approved.has(attribute.key))
})
const hasDraftValues = computed(() => draftAttributes.value.some(attribute => draftValues.value.get(attribute.key)))
defineExpose({ hasDraftValues })

watch(wizardStep, (step, previousStep) => {
  if (step) {
    heading.value?.focus()
  } else if (previousStep) {
    addButton.value?.$el.focus()
  }
}, { flush: 'post' })

function openWizard(): void {
  if (props.readonly || unavailable.value || !types.value.length) return
  draftType.value = ''
  draftSide.value = 'center'
  resetDetails()
  wizardStep.value = 'type'
}
// The auto-open fires once when the catalog is ready (also after a reload);
// deliberately closing the wizard keeps it closed for this creation.
const wizardAutoOpened = ref(false)
watch(
  () => props.autoOpenWizard === true && !unavailable.value && types.value.length > 0,
  ready => {
    if (ready && !wizardAutoOpened.value) {
      wizardAutoOpened.value = true
      openWizard()
    }
  },
  { immediate: true },
)
function closeWizard(): void {
  resetDetails()
  wizardStep.value = null
}
function resetDetails(): void {
  draftValues.value.clear()
  openAttribute.value = undefined
}
function back(): void {
  wizardStep.value = wizardStep.value === 'details' ? 'side' : 'type'
}
function chooseType(type: string): void {
  if (draftType.value !== type) resetDetails()
  draftType.value = type
  wizardStep.value = 'side'
}
function chooseSide(side: AspectSide): void {
  if (draftSide.value !== side) resetDetails()
  draftSide.value = side
  wizardStep.value = 'details'
}
function draftValueOptions(key: string, values: string[]) {
  const options = values.map(value => ({ value, label: valueLabel(draftType.value, draftSide.value, key, value) }))
  if (draftValues.value.get(key)) {
    options.unshift({ value: '', label: t('crossSection.wizard.clearValue') })
  }
  return options
}
function commitDraft(): void {
  if (!hasDraftValues.value) return
  const values = Object.fromEntries(draftAttributes.value.flatMap(({ key }) => {
    const value = draftValues.value.get(key)
    return value ? [[key, value]] : []
  }))
  const row = matchingRows.value.find(row => row.approvedKeys.length === 0)
  if (row) {
    row.values = { ...row.values, ...values }
  } else {
    rows.value.push({ type: draftType.value, side: draftSide.value, values, approvedKeys: [] })
  }
  closeWizard()
}
</script>
<template>
  <div class="cross-section-composer">
    <template v-if="!wizardStep">
      <p v-if="catalog.loading" role="status">{{ t('crossSection.wizard.loading') }}</p>
      <p v-else-if="catalog.failed" role="alert">{{ t('crossSection.loadFailed') }}</p>
      <p v-else-if="!types.length" role="status">{{ t('crossSection.noTypes') }}</p>
      <Button v-if="!readonly && !catalog.loading && (catalog.failed || !types.length)" :label="t('crossSection.reload')" text @click="catalog.reload()" />
    </template>
    <!-- A row that carries an existing observation (relationId) keeps its element
         identity: observing another element or side is always a new row with its
         own relation, never a re-key of an existing observation. -->
    <div v-for="{ row, index } in wizardStep ? [] : visibleRows" :key="`${row.type}-${row.side}-${index}`" class="observation">
      <label class="type-label">
        {{ t('crossSection.type') }}
        <Select
          v-model="row.type"
          size="small"
          :options="typeOptions"
          option-label="label"
          option-value="name"
          :disabled="readonly || row.relationId !== undefined || row.approvedKeys.length > 0 || unavailable"
          :aria-label="t('crossSection.type')"
          @change="changeType(row, row.type)"
        />
      </label>
      <label class="side-label">
        {{ t('crossSection.side') }}
        <Select
          v-model="row.side"
          size="small"
          :options="sideOptions"
          option-label="label"
          option-value="side"
          :disabled="readonly || row.relationId !== undefined || row.approvedKeys.length > 0 || unavailable"
          :aria-label="t('crossSection.side')"
        />
      </label>
      <label v-for="attribute in editableAttributes(row)" :key="attribute.key">
        {{ labels.label(attribute.key) }}
        <Select
          v-model="row.values[attribute.key]"
          size="small"
          :options="attribute.values.map(value => ({ value, label: valueLabel(row.type, row.side, attribute.key, value) }))"
          option-label="label"
          option-value="value"
          :disabled="readonly || unavailable"
          :aria-label="labels.label(attribute.key)"
          show-clear
        />
        <small v-if="row.values[attribute.key] && !attribute.values.includes(row.values[attribute.key]!)">{{ valueLabel(row.type, row.side, attribute.key, row.values[attribute.key]!) }}</small>
      </label>
      <template v-for="(value, key) in row.values" :key="key">
        <span v-if="!types.find(type => type.name === row.type)?.attributes.some(attribute => attribute.key === key)
          && !row.approvedKeys.includes(String(key))">{{ labels.label(key) }}: {{ valueLabel(row.type, row.side, key, value) }}</span>
      </template>
      <Button
        v-if="!readonly"
        class="remove-observation"
        icon="pi pi-times"
        :aria-label="t('crossSection.remove')"
        :disabled="row.approvedKeys.length > 0 || unavailable"
        severity="danger"
        text
        @click="remove(index)"
      />
    </div>

    <section v-if="wizardStep" class="wizard" :aria-labelledby="`${wizardId}-heading`">
      <div class="wizard-header">
        <Button
          v-if="wizardStep !== 'type'"
          icon="pi pi-arrow-left"
          :label="t('crossSection.wizard.back')"
          text
          severity="secondary"
          @click="back"
        />
        <Button
          class="wizard-close"
          icon="pi pi-times"
          :aria-label="t('crossSection.wizard.close')"
          text
          severity="secondary"
          @click="closeWizard"
        />
      </div>
      <div class="wizard-intro">
        <p :id="`${wizardId}-progress`" class="wizard-progress">{{ t('crossSection.wizard.stepOf', { current: stepNumber, total: steps.length }) }}</p>
        <h2
          :id="`${wizardId}-heading`"
          ref="stepHeading"
          class="wizard-question"
          tabindex="-1"
          :aria-describedby="wizardStep === 'type' ? `${wizardId}-progress` : `${wizardId}-progress ${wizardId}-context`"
        >
          {{ t(`crossSection.wizard.${wizardStep}`) }}
        </h2>
        <p v-if="wizardStep !== 'type'" :id="`${wizardId}-context`" class="wizard-context">
          {{ wizardStep === 'side' ? draftTypeLabel : t('crossSection.wizard.elementAndSide', { element: draftTypeLabel, side: t(`crossSection.sides.${draftSide}`) }) }}
        </p>
      </div>
      <div v-if="wizardStep === 'type'" class="wizard-choices wizard-types">
        <button v-for="type in typeOptions" :key="type.name" type="button" class="wizard-choice" @click="chooseType(type.name)">
          <span>{{ type.label }}</span>
          <i class="pi pi-chevron-right" aria-hidden="true" />
        </button>
      </div>
      <template v-else-if="wizardStep === 'side'">
        <p class="wizard-hint">{{ t('crossSection.wizard.direction') }}</p>
        <div class="wizard-choices wizard-sides">
          <button v-for="option in sideOptions" :key="option.side" type="button" class="wizard-choice" @click="chooseSide(option.side)">
            {{ option.label }}
          </button>
        </div>
      </template>
      <template v-else-if="draftAttributes.length > 0">
        <div v-for="(attribute, index) in draftAttributes" :key="attribute.key" class="wizard-detail">
          <button
            v-if="draftAttributes.length > 1"
            type="button"
            class="wizard-choice detail-toggle"
            :aria-expanded="openAttribute === attribute.key"
            :aria-controls="`${wizardId}-detail-${index}`"
            @click="openAttribute = openAttribute === attribute.key ? undefined : attribute.key"
          >
            <span>{{ labels.label(attribute.key) }}</span>
            <span v-if="draftValues.get(attribute.key) && openAttribute !== attribute.key" class="detail-value">
              {{ valueLabel(draftType, draftSide, attribute.key, draftValues.get(attribute.key)!) }}
            </span>
            <i class="pi pi-chevron-down" aria-hidden="true" />
          </button>
          <div :id="`${wizardId}-detail-${index}`" class="detail-field">
            <template v-if="draftAttributes.length === 1 || openAttribute === attribute.key">
              <label v-if="draftAttributes.length === 1" :for="`${wizardId}-value-${index}`">{{ labels.label(attribute.key) }}</label>
              <Select
                :model-value="draftValues.get(attribute.key)"
                :input-id="`${wizardId}-value-${index}`"
                :options="draftValueOptions(attribute.key, attribute.values)"
                option-label="label"
                option-value="value"
                :aria-label="labels.label(attribute.key)"
                :placeholder="t('crossSection.wizard.chooseValue')"
                @update:model-value="draftValues.set(attribute.key, $event)"
              />
            </template>
          </div>
        </div>
        <Button
          class="wizard-add"
          :label="t('crossSection.add')"
          severity="contrast"
          :disabled="!hasDraftValues"
          @click="commitDraft"
        />
      </template>
      <p v-else class="wizard-hint">{{ t('crossSection.wizard.nothingToObserve') }}</p>
    </section>

    <Button
      v-if="!readonly && !wizardStep && !unavailable && types.length"
      ref="addButton"
      class="observation-opener"
      :label="t('crossSection.add')"
      icon="pi pi-plus"
      text
      @click="openWizard"
    />
  </div>
</template>
<style scoped>
/* No fieldset box around an observation: it flows in one slim row
   whenever it fits (labelled type select, attribute selects, remove
   action) and wraps only when the panel runs out of width. */
.observation {
  display: flex;
  flex-wrap: wrap;
  gap: 0.25rem;
  margin: 0.25rem 0;
  padding: 0.25rem 0;
  border-bottom: 1px solid var(--p-content-border-color);
  align-items: flex-end;
}

.observation label {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  flex: 1 1 5rem;
  min-width: 4.5rem;
  font-size: 0.65rem;
  color: var(--p-text-muted-color);
}

.observation .p-select {
  width: 100%;
}

.observation small {
  font-size: 0.65rem;
  color: var(--p-text-muted-color);
}

.remove-observation {
  width: 1.5rem;
  height: 1.5rem;
  flex: 0 0 auto;
}

.observation > span {
  flex-basis: 100%;
}

.wizard {
  max-inline-size: 38rem;
  margin-inline: auto;
  padding-block-end: 1rem;
  font-size: 1rem;
}

.wizard-header {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  margin-block-end: 0.5rem;
}

.wizard .p-button,
.observation-opener {
  min-block-size: 44px;
  min-inline-size: 44px;
}

.wizard-close {
  margin-inline-start: auto;
}

.wizard-intro {
  margin-block-end: 1rem;
}

.wizard-progress,
.wizard-context,
.wizard-hint {
  margin: 0;
  font-size: 0.875rem;
  line-height: 1.4;
  color: var(--p-text-muted-color);
}

.wizard-question {
  margin: 0.25rem 0;
  scroll-margin-block-start: 4rem;
  font-size: 1.375rem;
  line-height: 1.2;
  font-weight: 650;
  overflow-wrap: anywhere;
}

.wizard-hint {
  margin-block-end: 0.75rem;
}

.wizard-choices {
  display: grid;
  gap: 0.5rem;
}

.wizard-types {
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr));
}

.wizard-sides {
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 5rem), 1fr));
}

.wizard-choice {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  min-block-size: 44px;
  min-width: 0;
  padding: 0.625rem 0.875rem;
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
  background: var(--p-content-background);
  color: var(--p-text-color);
  font: inherit;
  font-weight: 600;
  text-align: start;
  overflow-wrap: anywhere;
  cursor: pointer;
}

.wizard-choice:hover,
.wizard-choice[aria-expanded='true'] {
  background: var(--p-content-hover-background);
}

.wizard-choice:focus-visible,
.wizard-question:focus-visible {
  outline: 2px solid var(--p-primary-color);
  outline-offset: 2px;
}

.wizard-choice i {
  flex-shrink: 0;
  font-size: 0.75rem;
  color: var(--p-text-muted-color);
}

.wizard-sides .wizard-choice {
  justify-content: center;
  text-align: center;
}

.wizard-detail + .wizard-detail {
  margin-block-start: 0.5rem;
}

.detail-toggle {
  inline-size: 100%;
}

.detail-toggle[aria-expanded='true'] i {
  rotate: 180deg;
}

.detail-value {
  margin-inline-start: auto;
  color: var(--p-text-muted-color);
  font-weight: 400;
  text-align: end;
}

.detail-field label {
  display: block;
  margin-block-end: 0.375rem;
  font-weight: 600;
}

.detail-toggle + .detail-field:not(:empty) {
  margin-block-start: 0.5rem;
}

.wizard .detail-field .p-select {
  inline-size: 100%;
  min-block-size: 44px;
  font-size: 1rem;
}

.detail-field :deep(.p-select-label) {
  white-space: normal;
  overflow-wrap: anywhere;
}

.wizard-add {
  display: flex;
  margin: 1rem 0 0 auto;
}

@media (max-width: 480px) {
  .wizard-add {
    inline-size: 100%;
  }
}
</style>
