<script setup lang="ts">
import type { MeetingReport } from '../../api/sprints'
import DeveloperBadge from '../developer/DeveloperBadge.vue'
import { formatDateTime, statusLabel } from '../display/frenchDisplay'

/**
 * HTML meeting view of a sprint, closed or active (GET /api/sprints/{id}/meeting-report, already
 * restricted by the active task filters): read only, one row per participation. Initial and
 * revised totals are shown distinctly; the DoD is not part of the data. For an active sprint
 * (endedAt null) the end date reads "en cours" and the end status and revised values are "-".
 */
defineProps<{
  report: MeetingReport
}>()

const COMMENT_KIND_LABELS: Record<string, string> = {
  blockage: 'Blocage',
  closing: 'Clôture',
  archive: 'Archivage',
}

function points(value: number | null): string {
  return value === null ? '-' : String(value)
}
</script>

<template>
  <section data-testid="meeting-report">
    <h2 data-testid="meeting-report-name">{{ report.sprint.name }}</h2>
    <p>{{ formatDateTime(report.sprint.startedAt) }} - {{ report.sprint.endedAt === null ? 'en cours' : formatDateTime(report.sprint.endedAt) }}</p>
    <table>
      <thead>
        <tr>
          <th>Projet</th>
          <th>Titre</th>
          <th>Type</th>
          <th>Assignés</th>
          <th>Statut au début du sprint</th>
          <th>Statut à la fin du sprint</th>
          <th>Statut attendu</th>
          <th>Commentaires</th>
          <th>Story points prévus</th>
          <th>Total initial</th>
          <th>Story points réalisés</th>
          <th>Story points restants</th>
          <th>Total révisé</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in report.rows" :key="row.id" :data-testid="`meeting-row-${row.id}`">
          <td>{{ row.project.name }}</td>
          <td>{{ row.title }}</td>
          <td>{{ row.type.name }}</td>
          <td><DeveloperBadge v-for="assignee in row.assignees" :key="assignee.id" :developer="assignee" /></td>
          <td>{{ statusLabel(row.statusAtStart) }}</td>
          <td>{{ statusLabel(row.statusAtEnd) }}</td>
          <td>{{ statusLabel(row.expectedStatus) }}</td>
          <td>
            <p v-for="(comment, index) in row.comments" :key="index" :data-kind="comment.kind">
              <strong>{{ COMMENT_KIND_LABELS[comment.kind] ?? comment.kind }}</strong>
              <template v-if="comment.author"> (<DeveloperBadge :developer="comment.author" />)</template>: {{ comment.text }}
            </p>
          </td>
          <td>{{ points(row.storyPoints.planned) }}</td>
          <td>{{ points(row.storyPoints.initialTotal) }}</td>
          <td>{{ points(row.storyPoints.done) }}</td>
          <td>{{ points(row.storyPoints.revisedRemaining) }}</td>
          <td>{{ points(row.storyPoints.revisedTotal) }}</td>
        </tr>
      </tbody>
    </table>
  </section>
</template>
