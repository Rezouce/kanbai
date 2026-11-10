<script setup lang="ts">
import type { SprintCapacity } from '../../api/sprints'

/**
 * Capacity of the team's last closed sprints (most recent first, as given): the done story points
 * of the tasks planned at start and, separately, the Not planned volume. Nothing is rendered
 * without closed sprint.
 */
defineProps<{
  sprints: Pick<SprintCapacity, 'id' | 'name' | 'doneStoryPoints' | 'notPlannedStoryPoints'>[]
}>()
</script>

<template>
  <section v-if="sprints.length > 0" data-testid="sprint-capacity-history">
    <h3>Capacité des derniers sprints</h3>
    <ul>
      <li v-for="sprint in sprints" :key="sprint.id" :data-testid="`capacity-sprint-${sprint.id}`">
        <span>{{ sprint.name }}</span>
        <span :data-testid="`capacity-done-${sprint.id}`">Réalisés : {{ sprint.doneStoryPoints }}</span>
        <span :data-testid="`capacity-not-planned-${sprint.id}`">Not planned : {{ sprint.notPlannedStoryPoints }}</span>
      </li>
    </ul>
  </section>
</template>
