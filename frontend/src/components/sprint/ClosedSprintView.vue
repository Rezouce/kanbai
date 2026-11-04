<script setup lang="ts">
import type { ClosedSprintDetail } from '../../api/sprints'

/**
 * Read-only view of a closed sprint (GET /api/sprints/{id}): its tasks in the order they entered
 * the sprint, with the data of their participation (never the current task), the archive data and
 * the closing comment. Nothing here reopens or modifies the sprint.
 */
defineProps<{
  sprint: ClosedSprintDetail
}>()

/** Plain text of a TipTap document: the `text` nodes, one line per top-level block. */
function plainText(node: unknown): string {
  if (node === null || typeof node !== 'object') {
    return ''
  }
  const { type, text, content } = node as { type?: string; text?: string; content?: unknown[] }
  if (typeof text === 'string') {
    return text
  }
  const children = Array.isArray(content) ? content : []
  return children.map(plainText).join(type === 'doc' ? '\n' : '')
}

function points(value: number | null): string {
  return value === null ? '-' : String(value)
}
</script>

<template>
  <section data-testid="closed-sprint">
    <h2 data-testid="closed-sprint-name">{{ sprint.name }}</h2>
    <p>{{ sprint.startedAt }} - {{ sprint.endedAt }}</p>
    <ul>
      <li
        v-for="item in sprint.items"
        :key="item.occurrence.id"
        :data-testid="`closed-sprint-item-${item.task.id}`"
      >
        <span>{{ item.task.title }}</span>
        <span :data-testid="`item-status-start-${item.task.id}`">Start: {{ item.occurrence.statusAtStart ?? '-' }}</span>
        <span :data-testid="`item-status-end-${item.task.id}`">End: {{ item.occurrence.statusAtEnd ?? '-' }}</span>
        <span :data-testid="`item-planned-${item.task.id}`">Planned: {{ points(item.occurrence.plannedStoryPoints) }}</span>
        <span :data-testid="`item-done-${item.task.id}`">Done: {{ points(item.occurrence.doneStoryPoints) }}</span>
        <span :data-testid="`item-remaining-${item.task.id}`">Remaining: {{ points(item.occurrence.revisedRemainingStoryPoints) }}</span>
        <span v-if="item.occurrence.addedAfterStart" :data-testid="`item-not-planned-${item.task.id}`">Not planned</span>
        <p v-if="item.archive" :data-testid="`item-archived-${item.task.id}`">
          Archived<template v-if="item.archive.comment">: {{ item.archive.comment }}</template>
        </p>
        <p v-if="item.closingComment" :data-testid="`item-closing-comment-${item.task.id}`">
          {{ plainText(item.closingComment.content) }}
        </p>
      </li>
    </ul>
  </section>
</template>
