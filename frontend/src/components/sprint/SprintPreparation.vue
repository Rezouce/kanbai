<script setup lang="ts">
import { computed, ref } from 'vue'
import { capacityWarningMessage } from './capacityWarning'

type PlannedViolation = 'negative' | 'missing' | 'exceeds_estimate'

/**
 * Preparation step of the sprint start: the selected tasks with their planned story points. The
 * rule of the planned story points (App\Domain\Sprint\PlannedStoryPoints) is applied by the server
 * only (TASK 175): the items (prefilled planned value, violation) and the total come from the last
 * POST sprint-preparation response, passed by the parent. Every input emits change for the parent
 * to ask the server again; back and continue emit the current values for the parent to keep them.
 * A planned total that the server flags (capacity.warning) must be confirmed before continuing.
 */
const props = defineProps<{
  items: {
    id: number
    title: string
    estimatedStoryPoints: number | null
    plannedStoryPoints: number | null
    violation: PlannedViolation | null
  }[]
  /** totalPlannedStoryPoints of the server. */
  total: number
  /** The capacity check of the server (POST sprint-preparation), absent or null = no warning. */
  capacity?: {
    averageDoneStoryPoints: number | null
    deviationPercent: number | null
    thresholdPercent: number
    warning: boolean
  } | null
  /** A newer server check is pending: the displayed results may be stale. */
  checking?: boolean
}>()

const emit = defineEmits<{
  back: [planned: Record<number, number | null>]
  continue: [planned: Record<number, number | null>]
  change: [planned: Record<number, number | null>]
}>()

// Initialized once: later answers of the server do not overwrite what is being typed.
const values = ref<Record<number, number | null>>(
  Object.fromEntries(props.items.map((item) => [item.id, item.plannedStoryPoints])),
)

const valid = computed(() => props.items.every((item) => item.violation === null))
const capacityConfirmed = ref(false)
const canContinue = computed(
  () => valid.value && props.checking !== true && (props.capacity?.warning !== true || capacityConfirmed.value),
)

const messages: Record<PlannedViolation, string> = {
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
        <span v-if="item.violation" :data-testid="`planned-error-${item.id}`" :data-violation="item.violation">
          {{ messages[item.violation] }}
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
