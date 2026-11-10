<script setup lang="ts">
import { computed, ref } from 'vue'
import ConfirmedAction from '../confirm/ConfirmedAction.vue'
import { consequencesOf } from '../confirm/sensitiveOperations'
import { capacityDeviation, isCapacityWarning } from './capacityWarning'
import { startViolation, warnsMissingStoryPoints } from './startValidation'

/**
 * Last step before starting a sprint: tasks not Ready for work or missing required story points
 * are refused (no confirmation overrides them); tasks without story points allowed by the rules
 * are listed in a warning that must be confirmed. start emits the confirmation, for the parent
 * to send confirmMissingStoryPoints (the server checks everything again at the real start).
 */
const props = defineProps<{
  items: {
    id: number
    title: string
    estimatedStoryPoints: number | null
    plannedStoryPoints: number | null
    storyPointsRequired: boolean
    readyForWork: boolean
  }[]
  teamName?: string
  /** Generated name of the sprint ("Sprint <n> - <team>"), announced by the confirmation. */
  sprintName?: string
  averageDoneStoryPoints?: number | null
}>()

const emit = defineEmits<{
  back: []
  start: [confirmMissingStoryPoints: boolean]
}>()

const violations = computed(() =>
  Object.fromEntries(
    props.items.map((item) => [
      item.id,
      startViolation(item.readyForWork, item.estimatedStoryPoints, item.plannedStoryPoints, item.storyPointsRequired),
    ]),
  ),
)
const warned = computed(() =>
  props.items.filter((item) =>
    warnsMissingStoryPoints(item.estimatedStoryPoints, item.plannedStoryPoints, item.storyPointsRequired),
  ),
)
const confirmed = ref(false)
const canStart = computed(
  () =>
    Object.values(violations.value).every((violation) => violation === null) &&
    (warned.value.length === 0 || confirmed.value),
)

// Start date and time announced by the prompt: the moment it is opened.
const openedAt = ref(new Date())
const plannedTotal = computed(() => props.items.reduce((sum, item) => sum + (item.plannedStoryPoints ?? 0), 0))
const consequences = computed(() => {
  const lines = consequencesOf('start-sprint', {
    teamName: props.teamName,
    sprintName: props.sprintName,
    taskCount: props.items.length,
    plannedStoryPoints: plannedTotal.value,
    startsAt: openedAt.value,
  })
  if (warned.value.length > 0) {
    lines.push(...consequencesOf('missing-story-points', { taskTitles: warned.value.map((item) => item.title) }))
  }
  const average = props.averageDoneStoryPoints ?? null
  const deviation = capacityDeviation(plannedTotal.value, average)
  if (deviation !== null && isCapacityWarning(plannedTotal.value, average)) {
    lines.push(
      ...consequencesOf('capacity-warning', {
        deviationPercent: Math.round(deviation * 100),
        plannedStoryPoints: plannedTotal.value,
        averageDoneStoryPoints: average ?? 0,
      }),
    )
  }
  return lines
})

const messages = {
  not_ready_for_work: 'Pas Ready for work : ne peut pas entrer dans le sprint.',
  missing_required_story_points: 'Story points obligatoires : ne peut pas entrer dans le sprint.',
}
</script>

<template>
  <div>
    <ul>
      <li v-for="item in items" :key="item.id" :data-testid="`start-item-${item.id}`">
        <span>{{ item.title }}</span>
        <span>Prévus : {{ item.plannedStoryPoints ?? '-' }}</span>
        <span
          v-if="violations[item.id]"
          :data-testid="`start-violation-${item.id}`"
          :data-violation="violations[item.id]"
        >
          {{ messages[violations[item.id]!] }}
        </span>
      </li>
    </ul>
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
