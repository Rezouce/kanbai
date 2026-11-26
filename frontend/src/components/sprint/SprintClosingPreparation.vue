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
  /** The server agreed with the entries: the final action (slot actions) is now the main one. */
  verified?: boolean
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
        <tbody v-for="item in items" :key="item.id" class="closing-prep__task" :class="{ 'closing-prep__task--invalid': (checkOf(item.id)?.violations.length ?? 0) > 0 }">
          <tr :data-testid="`closing-item-${item.id}`">
            <td class="closing-prep__title">
              <span class="closing-prep__name">{{ item.title }}</span>
              <span class="closing-prep__meta">
                <span class="closing-prep__id">#{{ item.id }}</span>
                <DeveloperBadge v-for="a in item.assignees" :key="a.id" :developer="a" compact />
              </span>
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
                :value="entry(item.id).remaining ?? ''"
                :data-testid="`closing-remaining-${item.id}`"
                @input="onNumber(item.id, 'remaining', $event)"
              />
            </td>
            <td class="closing-prep__num closing-prep__revised" :data-testid="`closing-revised-${item.id}`">{{ checkOf(item.id)?.revisedTotalStoryPoints ?? '-' }}</td>
          </tr>
          <tr v-if="modified(item.id) || (checkOf(item.id)?.violations.length ?? 0) > 0" class="closing-prep__extra">
            <td colspan="7">
              <ul v-if="(checkOf(item.id)?.violations.length ?? 0) > 0" class="closing-prep__violations">
                <li
                  v-for="violation in checkOf(item.id)?.violations ?? []"
                  :key="violation"
                  :data-testid="`closing-violation-${item.id}`"
                  :data-violation="violation"
                >
                  {{ closingViolationLabel(violation) }}
                </li>
              </ul>
              <label v-if="modified(item.id)" class="closing-prep__comment">
                Commentaire (story points modifiés)
                <textarea
                  rows="2"
                  placeholder="Expliquez l'écart avec le total initial…"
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
      <span v-if="!canSubmit()" class="closing-prep__hint">Corrigez les erreurs signalées pour vérifier le sprint.</span>
      <slot name="actions" />
      <button type="button" :class="{ 'btn-primary': !verified }" data-testid="sprint-closing-submit" :disabled="!canSubmit()" @click="emit('submit', currentEntries())">
        Vérifier le sprint
      </button>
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
.closing-prep__task--invalid {
  background: color-mix(in srgb, var(--danger-soft) 45%, transparent);
}
.closing-prep__task--invalid:hover {
  background: color-mix(in srgb, var(--danger-soft) 65%, transparent);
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
.closing-prep__revised {
  font-weight: 600;
  color: var(--text);
}
.closing-prep__extra td {
  padding-top: 0;
  padding-bottom: 12px;
}
.closing-prep__violations {
  list-style: none;
  padding: 0;
  margin: 0 0 8px;
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.closing-prep__violations li {
  font-size: 12px;
  font-weight: 500;
  color: var(--danger-text);
  background: var(--danger-soft);
  border-radius: 999px;
  padding: 2px 10px;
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
