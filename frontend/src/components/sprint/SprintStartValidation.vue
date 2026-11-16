<script setup lang="ts">
import { computed, ref } from 'vue'
import ConfirmedAction from '../confirm/ConfirmedAction.vue'
import { consequencesOf } from '../confirm/sensitiveOperations'
import { startViolationMessage, type StartViolation } from './startValidation'

/**
 * Last step before starting a sprint. The violations (task not Ready for work: no confirmation
 * overrides it; task missing required story points: TASK 163, the task is excluded from the start
 * and listed as such, it does not block it), the tasks without story points allowed by the
 * rules (listed in a warning that must be confirmed) and the capacity check are computed by the
 * server (POST sprint-start-validation) and displayed as is. start emits the confirmation, for the
 * parent to send confirmMissingStoryPoints (the server checks everything again at the real start).
 */
const props = defineProps<{
  items: {
    id: number
    title: string
    plannedStoryPoints: number | null
    violation: StartViolation | null
    missingStoryPointsWarning: boolean
    /** Excluded from the start by the server (missing required story points), default false. */
    excluded?: boolean
  }[]
  teamName?: string
  /** Generated name of the sprint ("Sprint <n> - <team>"), announced by the confirmation. */
  sprintName?: string
  /** The capacity check of the server, absent or null = no capacity warning. */
  capacity?: {
    plannedStoryPoints: number
    averageDoneStoryPoints: number | null
    deviationPercent: number | null
    warning: boolean
  } | null
}>()

const emit = defineEmits<{
  back: []
  start: [confirmMissingStoryPoints: boolean]
}>()

const kept = computed(() => props.items.filter((item) => item.excluded !== true))
const excludedItems = computed(() => props.items.filter((item) => item.excluded === true))
const warned = computed(() => kept.value.filter((item) => item.missingStoryPointsWarning))
const confirmed = ref(false)
const canStart = computed(
  () =>
    kept.value.length > 0 &&
    kept.value.every((item) => item.violation === null) &&
    (warned.value.length === 0 || confirmed.value),
)

// Start date and time announced by the prompt: the moment it is opened.
const openedAt = ref(new Date())
const plannedTotal = computed(() => kept.value.reduce((sum, item) => sum + (item.plannedStoryPoints ?? 0), 0))
const consequences = computed(() => {
  const lines = consequencesOf('start-sprint', {
    teamName: props.teamName,
    sprintName: props.sprintName,
    taskCount: kept.value.length,
    plannedStoryPoints: plannedTotal.value,
    startsAt: openedAt.value,
  })
  if (warned.value.length > 0) {
    lines.push(...consequencesOf('missing-story-points', { taskTitles: warned.value.map((item) => item.title) }))
  }
  if (props.capacity?.warning === true) {
    lines.push(
      ...consequencesOf('capacity-warning', {
        deviationPercent: props.capacity.deviationPercent ?? 0,
        plannedStoryPoints: props.capacity.plannedStoryPoints,
        averageDoneStoryPoints: props.capacity.averageDoneStoryPoints ?? 0,
      }),
    )
  }
  return lines
})
</script>

<template>
  <div>
    <ul>
      <li v-for="item in items" :key="item.id" :data-testid="`start-item-${item.id}`">
        <span>{{ item.title }}</span>
        <span>Prévus : {{ item.plannedStoryPoints ?? '-' }}</span>
        <span v-if="item.excluded" :data-testid="`start-excluded-${item.id}`">Exclue du démarrage</span>
        <span v-if="item.violation" :data-testid="`start-violation-${item.id}`" :data-violation="item.violation">
          {{ startViolationMessage(item.violation) }}
        </span>
      </li>
    </ul>
    <div v-if="excludedItems.length > 0" data-testid="sprint-excluded-tasks" role="status">
      <p>Exclues du démarrage (story points obligatoires manquants) :</p>
      <ul>
        <li v-for="item in excludedItems" :key="item.id">{{ item.title }}</li>
      </ul>
    </div>
    <div v-if="warned.length > 0" data-testid="sprint-missing-sp-warning" role="alert">
      <p>Ces tâches n'ont pas de story points :</p>
      <ul>
        <li v-for="item in warned" :key="item.id">{{ item.title }}</li>
      </ul>
      <label>
        <input v-model="confirmed" type="checkbox" data-testid="sprint-missing-sp-confirm" />
        Démarrer quand même
      </label>
    </div>
    <button type="button" data-testid="sprint-start-back" @click="emit('back')">Retour</button>
    <ConfirmedAction
      trigger-label="Démarrer le sprint"
      trigger-test-id="sprint-start"
      :trigger-disabled="!canStart"
      title="Démarrer le sprint"
      :consequences="consequences"
      confirm-label="Démarrer le sprint"
      :action="() => emit('start', confirmed)"
      @opened="openedAt = new Date()"
    />
  </div>
</template>
