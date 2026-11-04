<script setup lang="ts">
import { computed, reactive } from 'vue'
import { closingViolations, revisedTotal, type ClosingViolation } from './closingEntry'

/**
 * First step of the sprint closing: for each task of the sprint, the done and remaining story
 * points are entered (empty = null) and checked as the server does (closingViolations()).
 * submit emits the entries, for the parent to have the server check them.
 */
const props = defineProps<{
  items: {
    id: number
    title: string
    assignees: string[]
    /** 'todo', 'in_progress' or 'done'. */
    status: string
    plannedStoryPoints: number | null
    initialTotalStoryPoints: number | null
  }[]
}>()

const emit = defineEmits<{
  back: []
  submit: [entries: { taskId: number; doneStoryPoints: number | null; remainingStoryPoints: number | null }[]]
}>()

const entries = reactive<Record<number, { done: number | null; remaining: number | null }>>({})

function entry(id: number) {
  return (entries[id] ??= { done: null, remaining: null })
}

function parse(event: Event): number | null {
  const value = (event.target as HTMLInputElement).value
  return value === '' ? null : Number(value)
}

const violations = computed(() =>
  Object.fromEntries(
    props.items.map((item) => [
      item.id,
      closingViolations(item.status === 'done', entry(item.id).done, entry(item.id).remaining),
    ]),
  ) as Record<number, ClosingViolation[]>,
)
const canSubmit = computed(() => Object.values(violations.value).every((list) => list.length === 0))

const messages: Record<ClosingViolation, string> = {
  done_story_points_required: 'Done story points are required.',
  invalid_done_story_points: 'Done story points must be 0 or more.',
  remaining_story_points_required: 'Remaining story points are required.',
  remaining_story_points_not_positive: 'Remaining story points must be greater than 0.',
  remaining_story_points_not_zero: 'A Done task has no remaining story points.',
}

function submit() {
  emit(
    'submit',
    props.items.map((item) => ({
      taskId: item.id,
      doneStoryPoints: entry(item.id).done,
      remainingStoryPoints: entry(item.id).remaining,
    })),
  )
}
</script>

<template>
  <div>
    <ul>
      <li v-for="item in items" :key="item.id" :data-testid="`closing-item-${item.id}`">
        <span>{{ item.title }}</span>
        <span>{{ item.assignees.join(', ') }}</span>
        <span :data-testid="`closing-status-${item.id}`">{{ item.status }}</span>
        <span>Planned: <span :data-testid="`closing-planned-${item.id}`">{{ item.plannedStoryPoints ?? '-' }}</span></span>
        <span>
          Initial total:
          <span :data-testid="`closing-initial-${item.id}`">{{ item.initialTotalStoryPoints ?? '-' }}</span>
        </span>
        <label>
          Done
          <input
            type="number"
            min="0"
            step="any"
            :value="entry(item.id).done ?? ''"
            :data-testid="`closing-done-${item.id}`"
            @input="entry(item.id).done = parse($event)"
          />
        </label>
        <label>
          Remaining
          <input
            type="number"
            min="0"
            step="any"
            :value="entry(item.id).remaining ?? ''"
            :data-testid="`closing-remaining-${item.id}`"
            @input="entry(item.id).remaining = parse($event)"
          />
        </label>
        <span>
          Revised total:
          <span :data-testid="`closing-revised-${item.id}`">{{
            revisedTotal(entry(item.id).done, entry(item.id).remaining) ?? '-'
          }}</span>
        </span>
        <span
          v-for="violation in violations[item.id]"
          :key="violation"
          :data-testid="`closing-violation-${item.id}`"
          :data-violation="violation"
        >
          {{ messages[violation] }}
        </span>
      </li>
    </ul>
    <button type="button" data-testid="sprint-closing-back" @click="emit('back')">Back</button>
    <button type="button" data-testid="sprint-closing-submit" :disabled="!canSubmit" @click="submit">
      Check the sprint
    </button>
  </div>
</template>
