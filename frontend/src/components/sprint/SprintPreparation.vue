<script setup lang="ts">
import { computed, ref } from 'vue'
import { checkPlanned, initialPlanned, plannedTotal } from './plannedStoryPoints'
import { capacityWarningMessage } from './capacityWarning'

/**
 * Preparation step of the sprint start: the selected tasks with their planned story points,
 * prefilled with the estimate (or with the values entered before going back to the selection).
 * Both back and continue emit the current values for the parent to keep them. A planned total
 * that the server flags (capacity.warning, computed by App\Domain\Sprint\CapacityDeviation) must
 * be confirmed before continuing. Every input emits change, for the parent to ask the server again.
 */
const props = defineProps<{
  items: { id: number; title: string; estimatedStoryPoints: number | null; storyPointsRequired: boolean }[]
  planned?: Record<number, number | null>
  /** The capacity check of the server (POST sprint-preparation), absent or null = no warning. */
  capacity?: {
    averageDoneStoryPoints: number | null
    deviationPercent: number | null
    thresholdPercent: number
    warning: boolean
  } | null
}>()

const emit = defineEmits<{
  back: [planned: Record<number, number | null>]
  continue: [planned: Record<number, number | null>]
  change: [planned: Record<number, number | null>]
}>()

const values = ref<Record<number, number | null>>(initialPlanned(props.items, props.planned ?? {}))

const violations = computed(() =>
  Object.fromEntries(
    props.items.map((item) => [
      item.id,
      checkPlanned(values.value[item.id] ?? null, item.estimatedStoryPoints, item.storyPointsRequired),
    ]),
  ),
)
const total = computed(() => plannedTotal(props.items.map((item) => values.value[item.id] ?? null)))
const valid = computed(() => Object.values(violations.value).every((violation) => violation === null))
const capacityConfirmed = ref(false)
const canContinue = computed(() => valid.value && (props.capacity?.warning !== true || capacityConfirmed.value))

const messages = {
  negative: 'Ne doit pas être négatif.',
  missing: 'Story points obligatoires.',
  exceeds_estimate: "Ne doit pas dépasser l'estimation.",
}

/** An empty (or invalid) input is null. */
function update(id: number, event: Event) {
  const raw = (event.target as HTMLInputElement).value
  const parsed = raw === '' ? Number.NaN : Number(raw)
  values.value = { ...values.value, [id]: Number.isFinite(parsed) ? parsed : null }
  emit('change', { ...values.value })
}
</script>

<template>
  <div>
    <ul>
      <li v-for="item in items" :key="item.id" :data-testid="`sprint-prep-${item.id}`">
        <span>{{ item.title }}</span>
        <span :data-testid="`estimated-${item.id}`">Estimation : {{ item.estimatedStoryPoints ?? '-' }}</span>
        <input
          type="number"
          min="0"
          step="any"
          :data-testid="`planned-${item.id}`"
          :value="values[item.id] ?? ''"
          @input="update(item.id, $event)"
        />
        <span
          v-if="violations[item.id]"
          :data-testid="`planned-error-${item.id}`"
          :data-violation="violations[item.id]"
        >
          {{ messages[violations[item.id]!] }}
        </span>
      </li>
    </ul>
    <p data-testid="sprint-planned-total">Total prévu : {{ total }}</p>
    <div v-if="capacity && capacity.warning" data-testid="sprint-capacity-warning" role="alert">
      <p>{{ capacityWarningMessage(total, capacity) }}</p>
      <label>
        <input v-model="capacityConfirmed" type="checkbox" data-testid="sprint-capacity-confirm" />
        Continuer quand même
      </label>
    </div>
    <button type="button" data-testid="sprint-preparation-back" @click="emit('back', { ...values })">Retour</button>
    <button
      type="button"
      data-testid="sprint-preparation-continue"
      :disabled="!canContinue"
      @click="emit('continue', { ...values })"
    >
      Continuer
    </button>
  </div>
</template>
