<script setup lang="ts">
import { inject } from 'vue'
import { routerKey } from 'vue-router'
import type { ClosedSprintDetail } from '../../api/sprints'
import { plainText } from '../richtext/plainText'
import DeveloperBadge from '../developer/DeveloperBadge.vue'
import { formatDateTime, statusLabel } from '../display/frenchDisplay'

/**
 * Read-only view of a closed sprint (GET /api/sprints/{id}): its tasks in the order they entered
 * the sprint, with the data of their participation (never the current task: the title, project and
 * assignees are the ones frozen at the closing, item.atClosing; item.task only serves the link to
 * the task detail), the archive data and the closing comment. Nothing here reopens or modifies the sprint.
 */
defineProps<{
  sprint: ClosedSprintDetail
}>()

// The component may be mounted without a router: the link stays a plain <a href> then.
const router = inject(routerKey, null)

function openTask(event: MouseEvent, taskId: number): void {
  if (router === null || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) {
    return
  }
  event.preventDefault()
  void router.push({ name: 'task-detail', params: { id: taskId } })
}

function taskHref(taskId: number): string {
  return router?.resolve({ name: 'task-detail', params: { id: taskId } }).href ?? `/tasks/${taskId}`
}

function points(value: number | null): string {
  return value === null ? '-' : String(value)
}
</script>

<template>
  <section data-testid="closed-sprint">
    <h2 data-testid="closed-sprint-name">{{ sprint.name }}</h2>
    <p>{{ formatDateTime(sprint.startedAt) }} - {{ formatDateTime(sprint.endedAt) }}</p>
    <ul>
      <li
        v-for="item in sprint.items"
        :key="item.occurrence.id"
        :data-testid="`closed-sprint-item-${item.task.id}`"
      >
        <a :href="taskHref(item.task.id)" @click="openTask($event, item.task.id)">{{ item.atClosing.title }}</a>
        <span :data-testid="`item-project-${item.task.id}`">Projet : {{ item.atClosing.project.name }}</span>
        <span :data-testid="`item-assignees-${item.task.id}`">
          <template v-if="item.atClosing.assignees.length > 0">
            <DeveloperBadge v-for="assignee in item.atClosing.assignees" :key="assignee.id" :developer="assignee" />
          </template>
          <template v-else>Aucun assigné</template>
        </span>
        <span :data-testid="`item-type-${item.task.id}`">Type : {{ item.occurrence.typeAtEntry.name }}</span>
        <span :data-testid="`item-status-start-${item.task.id}`">Début : {{ statusLabel(item.occurrence.statusAtStart) }}</span>
        <span :data-testid="`item-status-end-${item.task.id}`">Fin : {{ statusLabel(item.occurrence.statusAtEnd) }}</span>
        <span :data-testid="`item-expected-status-${item.task.id}`">Statut attendu : {{ statusLabel(item.occurrence.expectedStatus) }}</span>
        <span :data-testid="`item-planned-${item.task.id}`">Prévus : {{ points(item.occurrence.plannedStoryPoints) }}</span>
        <span :data-testid="`item-initial-${item.task.id}`">Initial : {{ points(item.occurrence.initialTotalStoryPoints) }}</span>
        <span :data-testid="`item-revised-${item.task.id}`">Révisé : {{ points(item.occurrence.revisedTotalStoryPoints) }}</span>
        <span :data-testid="`item-done-${item.task.id}`">Réalisés : {{ points(item.occurrence.doneStoryPoints) }}</span>
        <span :data-testid="`item-remaining-${item.task.id}`">Restants : {{ points(item.occurrence.revisedRemainingStoryPoints) }}</span>
        <span v-if="item.occurrence.addedAfterStart" :data-testid="`item-not-planned-${item.task.id}`">Not planned</span>
        <p v-if="item.archive" :data-testid="`item-archived-${item.task.id}`">
          Archivée<template v-if="item.archive.comment"> : {{ item.archive.comment }}</template>
        </p>
        <p v-if="item.closingComment" :data-testid="`item-closing-comment-${item.task.id}`">
          <DeveloperBadge v-if="item.closingComment.author" :developer="item.closingComment.author" />
          <time :datetime="item.closingComment.createdAt">{{ formatDateTime(item.closingComment.createdAt) }}</time>
          {{ plainText(item.closingComment.content) }}
        </p>
      </li>
    </ul>
  </section>
</template>
