<script setup lang="ts">
import type { TaskHistory } from '../../api/tasks'
import { plainText } from '../richtext/plainText'
import DeveloperBadge from '../developer/DeveloperBadge.vue'
import { formatDateTime, statusLabel } from '../display/frenchDisplay'

/**
 * Read-only history of a task (GET /api/tasks/{id}/history): the sprints it took part in with the
 * data of each participation (never the current task), the closing comments and the blockages.
 */
defineProps<{
  history: TaskHistory
}>()

function points(value: number | null): string {
  return value === null ? '-' : String(value)
}
</script>

<template>
  <section data-testid="task-history">
    <p v-if="history.archive" data-testid="task-history-archived">
      Archivée<template v-if="history.archive.archivedBy"> par <DeveloperBadge :developer="history.archive.archivedBy" /></template
      ><template v-if="history.archive.archivedAt"> le <time :datetime="history.archive.archivedAt">{{ formatDateTime(history.archive.archivedAt) }}</time></template
      ><template v-if="history.archive.comment"> : {{ history.archive.comment }}</template>
    </p>

    <h3>Sprints</h3>
    <p v-if="history.sprints.length === 0" data-testid="task-history-empty">Cette tâche n'a participé à aucun sprint.</p>
    <ul v-else class="task-history__sprints">
      <li
        v-for="entry in history.sprints"
        :key="entry.occurrence.id"
        :data-testid="`task-history-sprint-${entry.sprint.id}`"
      >
        <div class="task-history__head">
          <RouterLink
            v-if="entry.sprint.endedAt !== null"
            :to="{ name: 'sprint-meeting', params: { id: entry.sprint.id } }"
            :data-testid="`history-sprint-link-${entry.sprint.id}`"
            ><strong>{{ entry.sprint.name }}</strong></RouterLink
          >
          <strong v-else>{{ entry.sprint.name }}</strong>
          <span class="task-history__dates muted">{{ formatDateTime(entry.sprint.startedAt) }} - {{ entry.sprint.endedAt === null ? '' : formatDateTime(entry.sprint.endedAt) }}</span>
          <span v-if="entry.sprint.endedAt === null" class="pill pill--accent" :data-testid="`history-active-${entry.sprint.id}`">En cours</span>
          <span v-if="entry.occurrence.addedAfterStart" class="pill" :data-testid="`history-not-planned-${entry.sprint.id}`">Not planned</span>
        </div>
        <ul class="task-history__facts">
          <li class="pill pill--type" :data-testid="`history-type-${entry.sprint.id}`">Type à l'entrée : {{ entry.occurrence.typeAtEntry.name }}</li>
          <li class="pill" :data-testid="`history-status-start-${entry.sprint.id}`">Début : {{ statusLabel(entry.occurrence.statusAtStart) }}</li>
          <li class="pill" :data-testid="`history-status-end-${entry.sprint.id}`">Fin : {{ statusLabel(entry.occurrence.statusAtEnd) }}</li>
          <li class="pill" :data-testid="`history-expected-status-${entry.sprint.id}`">Statut attendu : {{ statusLabel(entry.occurrence.expectedStatus) }}</li>
          <li class="pill" :data-testid="`history-planned-${entry.sprint.id}`">Prévus : {{ points(entry.occurrence.plannedStoryPoints) }}</li>
          <li class="pill" :data-testid="`history-done-${entry.sprint.id}`">Réalisés : {{ points(entry.occurrence.doneStoryPoints) }}</li>
          <li class="pill" :data-testid="`history-remaining-${entry.sprint.id}`">Restants : {{ points(entry.occurrence.revisedRemainingStoryPoints) }}</li>
          <li class="pill" :data-testid="`history-initial-${entry.sprint.id}`">Total initial : {{ points(entry.occurrence.initialTotalStoryPoints) }}</li>
          <li class="pill" :data-testid="`history-revised-${entry.sprint.id}`">Total révisé : {{ points(entry.occurrence.revisedTotalStoryPoints) }}</li>
        </ul>
        <p v-if="entry.closingComment" class="task-history__comment" :data-testid="`history-closing-comment-${entry.sprint.id}`">
          {{ plainText(entry.closingComment.content) }}
        </p>
        <ul v-if="entry.blockages.length > 0">
          <li
            v-for="blockage in entry.blockages"
            :key="blockage.id"
            :data-testid="`history-sprint-blockage-${entry.sprint.id}-${blockage.id}`"
          >
            {{ blockage.comment }}
          </li>
        </ul>
      </li>
    </ul>

    <h3>Blocages</h3>
    <ul>
      <li
        v-for="blockage in history.blockages"
        :key="blockage.id"
        :data-testid="`task-history-blockage-${blockage.id}`"
      >
        <span>{{ blockage.comment }}</span>
        <span>Bloquée par <DeveloperBadge :developer="blockage.blockedBy" /> le {{ formatDateTime(blockage.blockedAt) }}</span>
        <span v-if="blockage.unblockedAt" :data-testid="`blockage-unblocked-${blockage.id}`">
          Débloquée<template v-if="blockage.unblockedBy"> par <DeveloperBadge :developer="blockage.unblockedBy" /></template> le {{ formatDateTime(blockage.unblockedAt) }}
        </span>
      </li>
    </ul>
  </section>
</template>

<style scoped>
.task-history__sprints {
  list-style: none;
  padding: 0;
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.task-history__head {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 6px 10px;
}
.task-history__dates {
  font-size: 12px;
}
.task-history__facts {
  list-style: none;
  padding: 0;
  margin: 6px 0 0;
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.task-history__comment {
  margin: 6px 0 0;
}
</style>
