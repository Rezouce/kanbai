<script setup lang="ts">
import { computed, reactive } from 'vue'
import { closingViolationLabel, closingViolations, commentRequired, revisedTotal, storyPointsModified, type ClosingViolation } from './closingEntry'

/**
 * First step of the sprint closing: for each task of the sprint, the done and remaining story
 * points are entered (empty = null) and checked as the server does (closingViolations()).
 * A modification of the story points (revised total different from the initial total, or, the
 * total unchanged, done or remaining different from the planned split; TASK 123, 145) shows a
 * comment field, required (TASK 053). submit emits the entries, for the parent to have the server
 * check them. change (no argument) is emitted at each edit of an input or of the comment (TASK 146),
 * for the parent to invalidate the previous check.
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
  change: []
  submit: [
    entries: {
      taskId: number
      doneStoryPoints: number | null
      remainingStoryPoints: number | null
      comment: string | null
    }[],
  ]
}>()

const entries = reactive<Record<number, { done: number | null; remaining: number | null; comment: string }>>({})

function entry(id: number) {
  return (entries[id] ??= { done: null, remaining: null, comment: '' })
}

function parse(event: Event): number | null {
  const value = (event.target as HTMLInputElement).value
  return value === '' ? null : Number(value)
}

function onNumber(id: number, field: 'done' | 'remaining', event: Event) {
  entry(id)[field] = parse(event)
  emit('change')
}

function onComment(id: number, event: Event) {
  entry(id).comment = (event.target as HTMLTextAreaElement).value
  emit('change')
}

function modified(item: (typeof props.items)[number]): boolean {
  return storyPointsModified(item.initialTotalStoryPoints, entry(item.id).done, entry(item.id).remaining, item.plannedStoryPoints)
}

/** The trimmed comment, only when the story points are modified and it is not blank. */
function sentComment(item: (typeof props.items)[number]): string | null {
  const comment = entry(item.id).comment.trim()
  return modified(item) && comment !== '' ? comment : null
}

const violations = computed(() =>
  Object.fromEntries(
    props.items.map((item) => {
      const { done, remaining } = entry(item.id)
      const list = closingViolations(item.status === 'done', done, remaining)
      if (commentRequired(item.initialTotalStoryPoints, done, remaining, sentComment(item), item.plannedStoryPoints)) {
        list.push('comment_required')
      }
      return [item.id, list]
    }),
  ) as Record<number, ClosingViolation[]>,
)
const canSubmit = computed(() => Object.values(violations.value).every((list) => list.length === 0))

function submit() {
  emit(
    'submit',
    props.items.map((item) => ({
      taskId: item.id,
      doneStoryPoints: entry(item.id).done,
      remainingStoryPoints: entry(item.id).remaining,
      comment: sentComment(item),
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
        <span>Prévus : <span :data-testid="`closing-planned-${item.id}`">{{ item.plannedStoryPoints ?? '-' }}</span></span>
        <span>
          Total initial :
          <span :data-testid="`closing-initial-${item.id}`">{{ item.initialTotalStoryPoints ?? '-' }}</span>
        </span>
        <label>
          Réalisés
          <input
            type="number"
            min="0"
            step="any"
            :value="entry(item.id).done ?? ''"
            :data-testid="`closing-done-${item.id}`"
            @input="onNumber(item.id, 'done', $event)"
          />
        </label>
        <label>
          Restants
          <input
            type="number"
            min="0"
            step="any"
            :value="entry(item.id).remaining ?? ''"
            :data-testid="`closing-remaining-${item.id}`"
            @input="onNumber(item.id, 'remaining', $event)"
          />
        </label>
        <span>
          Total révisé :
          <span :data-testid="`closing-revised-${item.id}`">{{
            revisedTotal(entry(item.id).done, entry(item.id).remaining) ?? '-'
          }}</span>
        </span>
        <label v-if="modified(item)">
          Commentaire
          <textarea
            :value="entry(item.id).comment"
            :data-testid="`closing-comment-${item.id}`"
            @input="onComment(item.id, $event)"
          />
        </label>
        <span
          v-for="violation in violations[item.id]"
          :key="violation"
          :data-testid="`closing-violation-${item.id}`"
          :data-violation="violation"
        >
          {{ closingViolationLabel(violation) }}
        </span>
      </li>
    </ul>
    <button type="button" data-testid="sprint-closing-back" @click="emit('back')">Retour</button>
    <button type="button" data-testid="sprint-closing-submit" :disabled="!canSubmit" @click="submit">
      Vérifier le sprint
    </button>
  </div>
</template>
