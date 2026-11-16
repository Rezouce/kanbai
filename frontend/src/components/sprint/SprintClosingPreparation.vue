<script setup lang="ts">
import { reactive } from 'vue'
import DeveloperBadge from '../developer/DeveloperBadge.vue'
import { closingViolationLabel } from './closingEntry'
import { statusLabel } from '../display/frenchDisplay'

/** One entry of the closing page, as sent to the server. */
type ClosingPageEntry = {
  taskId: number
  doneStoryPoints: number | null
  remainingStoryPoints: number | null
  comment: string | null
}

/** The rule results of the server for a task (an item of POST .../closing-validation). */
type ClosingCheck = {
  taskId: number
  violations: string[]
  storyPointsModified: boolean
  revisedTotalStoryPoints: number | null
}

/**
 * First step of the sprint closing: for each task of the sprint, the done and remaining story
 * points are entered (empty = null). The closing rule (App\Domain\Sprint\SprintClosingRule) is
 * applied by the server only (TASK 175): the violations, the revised total and whether the story
 * points are modified (comment field, TASK 053) come from the checks of the last
 * closing-validation, passed by the parent. Every edit emits change with the current entries (for
 * the parent to invalidate the previous check and have the server check them, TASK 146); submit
 * emits them for the server check that offers the final closing.
 */
const props = defineProps<{
  items: {
    id: number
    title: string
    assignees: { id: number; name: string; avatar: string | null }[]
    /** 'todo', 'in_progress' or 'done'. */
    status: string
    plannedStoryPoints: number | null
    initialTotalStoryPoints: number | null
  }[]
  /** Items of the last closing-validation response; null or absent = not checked yet. */
  checks?: ClosingCheck[] | null
}>()

const emit = defineEmits<{
  back: []
  change: [entries: ClosingPageEntry[]]
  submit: [entries: ClosingPageEntry[]]
}>()

const entries = reactive<Record<number, { done: number | null; remaining: number | null; comment: string }>>({})

function entry(id: number) {
  return (entries[id] ??= { done: null, remaining: null, comment: '' })
}

function checkOf(id: number): ClosingCheck | undefined {
  return props.checks?.find((check) => check.taskId === id)
}

/** The server says the story points are modified: a comment is asked. */
function modified(id: number): boolean {
  return checkOf(id)?.storyPointsModified === true
}

/** The trimmed comment, only when the comment field is shown and it is not blank. */
function sentComment(id: number): string | null {
  const comment = entry(id).comment.trim()
  return modified(id) && comment !== '' ? comment : null
}

function currentEntries(): ClosingPageEntry[] {
  return props.items.map((item) => ({
    taskId: item.id,
    doneStoryPoints: entry(item.id).done,
    remainingStoryPoints: entry(item.id).remaining,
    comment: sentComment(item.id),
  }))
}

function parse(event: Event): number | null {
  const value = (event.target as HTMLInputElement).value
  return value === '' ? null : Number(value)
}

function onNumber(id: number, field: 'done' | 'remaining', event: Event) {
  entry(id)[field] = parse(event)
  emit('change', currentEntries())
}

function onComment(id: number, event: Event) {
  entry(id).comment = (event.target as HTMLTextAreaElement).value
  emit('change', currentEntries())
}

function canSubmit(): boolean {
  return (props.checks ?? []).every((check) => check.violations.length === 0)
}
</script>

<template>
  <div>
    <ul>
      <li v-for="item in items" :key="item.id" :data-testid="`closing-item-${item.id}`">
        <span>{{ item.title }}</span>
        <span><DeveloperBadge v-for="a in item.assignees" :key="a.id" :developer="a" /></span>
        <span :data-testid="`closing-status-${item.id}`">{{ statusLabel(item.status) }}</span>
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
          <span :data-testid="`closing-revised-${item.id}`">{{ checkOf(item.id)?.revisedTotalStoryPoints ?? '-' }}</span>
        </span>
        <label v-if="modified(item.id)">
          Commentaire
          <textarea
            :value="entry(item.id).comment"
            :data-testid="`closing-comment-${item.id}`"
            @input="onComment(item.id, $event)"
          />
        </label>
        <span
          v-for="violation in checkOf(item.id)?.violations ?? []"
          :key="violation"
          :data-testid="`closing-violation-${item.id}`"
          :data-violation="violation"
        >
          {{ closingViolationLabel(violation) }}
        </span>
      </li>
    </ul>
    <button type="button" data-testid="sprint-closing-back" @click="emit('back')">Retour</button>
    <button type="button" data-testid="sprint-closing-submit" :disabled="!canSubmit()" @click="emit('submit', currentEntries())">
      Vérifier le sprint
    </button>
  </div>
</template>
