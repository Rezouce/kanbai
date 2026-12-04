<script setup lang="ts">
import { computed } from 'vue';
import type { TaskDetail } from './task.js';

/**
 * The pull/merge requests linked to the task: the open or merged ones whose description closes
 * its issue, as the forge links them. A task can have several. Hidden when there is none.
 */
const props = defineProps<{ task: TaskDetail }>();

const gitlab = computed(() => props.task.repo.forge === 'gitlab');

/** `#30` on GitHub, `!30` on GitLab, from the last segment of the URL; the URL otherwise. */
function label(url: string): string {
  const number = /\/(\d+)\/?$/.exec(url)?.[1];
  if (number === undefined) return url;
  return gitlab.value ? `Merge request !${number}` : `Pull request #${number}`;
}

const requests = computed(() =>
  props.task.closingChangeRequests.map((request) => ({
    url: request.url,
    merged: request.merged,
    label: label(request.url),
  })),
);
</script>

<template>
  <section
    v-if="requests.length > 0"
    class="flex flex-col gap-2 rounded-card border border-border bg-surface p-4"
    :aria-label="gitlab ? 'Merge requests' : 'Pull requests'"
    data-testid="closing-change-requests"
  >
    <h3 class="m-0 text-[13px] font-semibold text-text-secondary">
      {{ gitlab ? 'Merge requests' : 'Pull requests' }}
    </h3>
    <ul class="m-0 flex list-none flex-col gap-1 p-0 text-[13px]">
      <li
        v-for="request in requests"
        :key="request.url"
        class="flex flex-wrap items-baseline justify-between gap-x-2"
        data-testid="closing-change-request"
        :data-merged="request.merged"
      >
        <a
          :href="request.url"
          :title="request.url"
          target="_blank"
          rel="noopener noreferrer"
          class="break-all text-accent-text no-underline hover:underline"
          >{{ request.label }}</a
        >
        <span class="text-[12px] text-text-muted">{{ request.merged ? 'Merged' : 'Open' }}</span>
      </li>
    </ul>
  </section>
</template>
