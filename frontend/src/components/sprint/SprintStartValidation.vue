<script setup lang="ts">
import { computed, ref } from 'vue'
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

const messages = {
  not_ready_for_work: 'Not Ready for work: cannot enter the sprint.',
  missing_required_story_points: 'Story points are required: cannot enter the sprint.',
}
</script>

<template>
  <div>
    <ul>
      <li v-for="item in items" :key="item.id" :data-testid="`start-item-${item.id}`">
        <span>{{ item.title }}</span>
        <span>Planned: {{ item.plannedStoryPoints ?? '-' }}</span>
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
      <p>These tasks have no story points:</p>
      <ul>
        <li v-for="item in warned" :key="item.id">{{ item.title }}</li>
      </ul>
      <label>
        <input v-model="confirmed" type="checkbox" data-testid="sprint-missing-sp-confirm" />
        Start anyway
      </label>
    </div>
    <button type="button" data-testid="sprint-start-back" @click="emit('back')">Back</button>
    <button type="button" data-testid="sprint-start" :disabled="!canStart" @click="emit('start', confirmed)">
      Start the sprint
    </button>
  </div>
</template>
