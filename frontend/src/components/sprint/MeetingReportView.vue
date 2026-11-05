<script setup lang="ts">
import type { MeetingReport } from '../../api/sprints'

/**
 * HTML meeting view of a closed sprint (GET /api/sprints/{id}/meeting-report, already restricted
 * by the active task filters): read only, one row per participation. Initial and revised totals
 * are shown distinctly; the DoD is not part of the data.
 */
defineProps<{
  report: MeetingReport
}>()

const EXPECTED_LABELS: Record<string, string> = {
  in_progress: 'In progress',
  done: 'Done',
  not_planned: 'Not planned',
}

function points(value: number | null): string {
  return value === null ? '-' : String(value)
}

function status(value: string | null): string {
  return value === null ? 'Not planned' : value
}
</script>

<template>
  <section data-testid="meeting-report">
    <h2 data-testid="meeting-report-name">{{ report.sprint.name }}</h2>
    <p>{{ report.sprint.startedAt }} - {{ report.sprint.endedAt }}</p>
    <table>
      <thead>
        <tr>
          <th>Project</th>
          <th>Title</th>
          <th>Type</th>
          <th>Assignees</th>
          <th>Status at start</th>
          <th>Status at end</th>
          <th>Expected status</th>
          <th>Comments</th>
          <th>Planned</th>
          <th>Initial total</th>
          <th>Done</th>
          <th>Remaining</th>
          <th>Revised total</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in report.rows" :key="row.id" :data-testid="`meeting-row-${row.id}`">
          <td>{{ row.project.name }}</td>
          <td>{{ row.title }}</td>
          <td>{{ row.type.name }}</td>
          <td>{{ row.assignees.map((assignee) => assignee.name).join(', ') }}</td>
          <td>{{ status(row.statusAtStart) }}</td>
          <td>{{ status(row.statusAtEnd) }}</td>
          <td>{{ EXPECTED_LABELS[row.expectedStatus] ?? row.expectedStatus }}</td>
          <td>
            <p v-for="(comment, index) in row.comments" :key="index" :data-kind="comment.kind">
              <strong>{{ comment.kind }}</strong>
              <template v-if="comment.author"> ({{ comment.author.name }})</template>: {{ comment.text }}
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
