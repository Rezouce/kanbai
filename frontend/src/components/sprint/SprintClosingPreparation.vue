<script setup lang="ts">
import { onMounted, reactive, watch } from 'vue'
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
 * closing-validation, passed by the parent. The initial entries (mount) and every edit emit change
 * with the current entries, for the parent to invalidate the previous check and have the server
 * check them (TASK 146); there is no separate « check » button: the final action (slot actions) is
 * enabled by the parent as soon as the server accepts the entries.
 * A violation is not shown as a message: the field it is about (done, remaining or comment) is
 * highlighted (aria-invalid), with the French message as tooltip and accessible description.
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
    /** Added during the sprint: no comment is asked for a modification of its story points. */
    addedAfterStart?: boolean
  }[]
  /** Items of the last closing-validation response; null or absent = not checked yet. */
  checks?: ClosingCheck[] | null
}>()

const emit = defineEmits<{
  back: []
  change: [entries: ClosingPageEntry[]]
}>()

const entries = reactive<Record<number, { done: number | null; remaining: number | null; comment: string }>>({})

/** A task still to do at the end of the sprint: nothing is done, its done value starts at 0 (editable). */
function entry(id: number) {
  const stillToDo = props.items.find((item) => item.id === id)?.status === 'todo'
  return (entries[id] ??= { done: stillToDo ? 0 : null, remaining: null, comment: '' })
}

function checkOf(id: number): ClosingCheck | undefined {
  return props.checks?.find((check) => check.taskId === id)
}

/**
 * The server says the story points are modified: a comment is asked, except for a task without
 * planned story points (added during the sprint, or planned without any): the gap is expected
 * (SprintClosingRule).
 */
function modified(id: number): boolean {
  const item = props.items.find((candidate) => candidate.id === id)
  const withoutPlannedStoryPoints = item === undefined || item.addedAfterStart === true || item.plannedStoryPoints === null
  return checkOf(id)?.storyPointsModified === true && !withoutPlannedStoryPoints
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

/** The entries last emitted: the parent has the server check exactly these. */
let lastEmitted = ''

function emitChange() {
  const entries = currentEntries()
  lastEmitted = JSON.stringify(entries)
  emit('change', entries)
}

function onNumber(id: number, field: 'done' | 'remaining', event: Event) {
  entry(id)[field] = parse(event)
  emitChange()
}

function onComment(id: number, event: Event) {
  entry(id).comment = (event.target as HTMLTextAreaElement).value
  emitChange()
}

// A new answer of the server can show or hide a comment field: the entries then change (a hidden
// comment is not sent) and are emitted again, so the entries the parent closes with are always
// the displayed ones.
watch(
  () => props.checks,
  () => {
    if (lastEmitted !== '' && JSON.stringify(currentEntries()) !== lastEmitted) {
      emitChange()
    }
  },
)

/** The field each violation code is about: the field is highlighted instead of a message being shown. */
const FIELD_OF_VIOLATION: Record<string, 'done' | 'remaining' | 'comment'> = {
  done_story_points_required: 'done',
  invalid_done_story_points: 'done',
  remaining_story_points_required: 'remaining',
  remaining_story_points_not_positive: 'remaining',
  remaining_story_points_not_zero: 'remaining',
  comment_required: 'comment',
}

function violationsOf(id: number, field: 'done' | 'remaining' | 'comment'): string[] {
  return (checkOf(id)?.violations ?? []).filter((violation) => FIELD_OF_VIOLATION[violation] === field)
}

/** Ids of the (visually hidden) violation messages of a field, for aria-describedby. */
function describedBy(id: number, field: 'done' | 'remaining' | 'comment'): string | undefined {
  const ids = violationsOf(id, field).map((violation) => `closing-violation-${id}-${violation}`)
  return ids.length > 0 ? ids.join(' ') : undefined
}

/** The French messages of a field, as its tooltip; undefined when the field is fine. */
function fieldTitle(id: number, field: 'done' | 'remaining' | 'comment'): string | undefined {
  const labels = violationsOf(id, field).map((violation) => closingViolationLabel(violation))
  return labels.length > 0 ? labels.join(' ') : undefined
}

function hasViolations(): boolean {
  return (props.checks ?? []).some((check) => check.violations.length > 0)
}

// The prefilled values (done = 0 for a task still to do) are checked by the server right away.
onMounted(emitChange)
</script>

<template>
  <div class="closing-prep">
    <div class="closing-prep__scroll">
      <table class="closing-prep__table">
        <thead>
          <tr>
            <th scope="col">Tâche</th>
            <th scope="col">Statut</th>
            <th scope="col" class="closing-prep__num">Prévus</th>
            <th scope="col" class="closing-prep__num">Total initial</th>
            <th scope="col" class="closing-prep__num">Réalisés</th>
            <th scope="col" class="closing-prep__num">Restants</th>
            <th scope="col" class="closing-prep__num">Total révisé</th>
          </tr>
        </thead>
        <tbody v-for="item in items" :key="item.id" class="closing-prep__task">
          <tr :data-testid="`closing-item-${item.id}`">
            <td class="closing-prep__title">
              <span class="closing-prep__name">{{ item.title }}</span>
              <span class="closing-prep__meta">
                <span class="closing-prep__id">#{{ item.id }}</span>
                <DeveloperBadge v-for="a in item.assignees" :key="a.id" :developer="a" compact />
              </span>
              <!-- The messages stay available to assistive technologies; on screen, the fields are highlighted. -->
              <span
                v-for="violation in checkOf(item.id)?.violations ?? []"
                :id="`closing-violation-${item.id}-${violation}`"
                :key="violation"
                class="visually-hidden"
                :data-testid="`closing-violation-${item.id}`"
                :data-violation="violation"
              >{{ closingViolationLabel(violation) }}</span>
            </td>
            <td>
              <span class="pill" :class="`closing-prep__status--${item.status}`" :data-testid="`closing-status-${item.id}`">{{ statusLabel(item.status) }}</span>
            </td>
            <td class="closing-prep__num" :data-testid="`closing-planned-${item.id}`">{{ item.plannedStoryPoints ?? '-' }}</td>
            <td class="closing-prep__num" :data-testid="`closing-initial-${item.id}`">{{ item.initialTotalStoryPoints ?? '-' }}</td>
            <td class="closing-prep__num">
              <input
                type="number"
                min="0"
                step="any"
                inputmode="decimal"
                :aria-label="`Story points réalisés de « ${item.title} »`"
                :aria-invalid="violationsOf(item.id, 'done').length > 0 ? 'true' : undefined"
                :aria-describedby="describedBy(item.id, 'done')"
                :title="fieldTitle(item.id, 'done')"
                :value="entry(item.id).done ?? ''"
                :data-testid="`closing-done-${item.id}`"
                @input="onNumber(item.id, 'done', $event)"
              />
            </td>
            <td class="closing-prep__num">
              <input
                type="number"
                min="0"
                step="any"
                inputmode="decimal"
                :aria-label="`Story points restants de « ${item.title} »`"
                :aria-invalid="violationsOf(item.id, 'remaining').length > 0 ? 'true' : undefined"
                :aria-describedby="describedBy(item.id, 'remaining')"
                :title="fieldTitle(item.id, 'remaining')"
                :value="entry(item.id).remaining ?? ''"
                :data-testid="`closing-remaining-${item.id}`"
                @input="onNumber(item.id, 'remaining', $event)"
              />
            </td>
            <td class="closing-prep__num closing-prep__revised" :data-testid="`closing-revised-${item.id}`">{{ checkOf(item.id)?.revisedTotalStoryPoints ?? '-' }}</td>
          </tr>
          <tr v-if="modified(item.id)" class="closing-prep__extra">
            <td colspan="7">
              <label class="closing-prep__comment">
                Commentaire (story points modifiés)
                <textarea
                  rows="2"
                  placeholder="Expliquez l'écart avec le total initial…"
                  :aria-invalid="violationsOf(item.id, 'comment').length > 0 ? 'true' : undefined"
                  :aria-describedby="describedBy(item.id, 'comment')"
                  :title="fieldTitle(item.id, 'comment')"
                  :value="entry(item.id).comment"
                  :data-testid="`closing-comment-${item.id}`"
                  @input="onComment(item.id, $event)"
                />
              </label>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="closing-prep__actions">
      <button type="button" data-testid="sprint-closing-back" @click="emit('back')">Retour</button>
      <span class="closing-prep__spacer"></span>
      <span v-if="hasViolations()" class="closing-prep__hint">Complétez ou corrigez les champs surlignés pour terminer le sprint.</span>
      <slot name="actions" />
    </div>
  </div>
</template>

<style scoped>
.closing-prep {
  display: flex;
  flex-direction: column;
  gap: 16px;
}
.closing-prep__scroll {
  overflow-x: auto;
  border: 1px solid var(--border);
  border-radius: var(--radius-card);
  background: var(--surface);
}
.closing-prep__table {
  margin: 0;
  border: 0;
  border-radius: 0;
  min-width: 760px;
}
.closing-prep__table th {
  white-space: nowrap;
}
.closing-prep__num {
  text-align: right;
  width: 1%;
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}
.closing-prep__task + .closing-prep__task tr:first-child td {
  border-top: 1px solid var(--border);
}
.closing-prep__task tr td {
  border-bottom: 0;
  vertical-align: middle;
}
.closing-prep__task:hover {
  background: var(--surface-muted);
}
.closing-prep__title {
  min-width: 240px;
}
.closing-prep__name {
  display: block;
  font-weight: 500;
  color: var(--text);
}
.closing-prep__meta {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-top: 2px;
}
.closing-prep__id {
  font-size: 11px;
  color: var(--text-muted);
}
.closing-prep__status--in_progress {
  background: var(--accent-soft);
  color: var(--accent-text);
}
.closing-prep__status--done {
  background: var(--success-soft);
  color: var(--success-text);
}
.closing-prep__table input[type='number'] {
  width: 84px;
  text-align: right;
  min-height: 32px;
  padding: 4px 8px;
}
/* A field the server refuses (missing or invalid value): highlighted, its message as tooltip. */
.closing-prep__table [aria-invalid='true'] {
  border-color: var(--danger);
  background: var(--danger-soft);
}
.closing-prep__table [aria-invalid='true']:focus {
  box-shadow: 0 0 0 3px color-mix(in srgb, var(--danger) 25%, transparent);
}
.closing-prep__revised {
  font-weight: 600;
  color: var(--text);
}
.closing-prep__extra td {
  padding-top: 0;
  padding-bottom: 12px;
}
.closing-prep__comment {
  display: flex;
  max-width: 640px;
}
.closing-prep__comment textarea {
  min-height: 56px;
}
.closing-prep__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}
.closing-prep__spacer {
  flex: 1;
}
.closing-prep__hint {
  font-size: 12px;
  color: var(--danger-text);
}
</style>
