<script setup lang="ts">
import { computed } from 'vue';
import type { TaskDetail } from './task.js';

/**
 * The pull/merge requests linked to the task, as the forge links them: the open or merged ones
 * that close its issue, then those that only mention it (`Refs #12`, or a `Closes #12` in a
 * request that targets another branch than the default one). A task can have several. Hidden
 * when there is none.
 */
const props = defineProps<{ task: TaskDetail }>();

const gitlab = computed(() => props.task.repo.forge === 'gitlab');

type LinkedRequest = TaskDetail['linkedChangeRequests'][number];

/**
 * `Pull request #30` on GitHub, `Merge request !30` on GitLab, with the repository path when the
 * request belongs to another repository (`acme/web#30`).
 */
function label(request: LinkedRequest): string {
  const sameRepo = request.path.toLowerCase() === props.task.repo.path.toLowerCase();
  const reference = `${sameRepo ? '' : request.path}${gitlab.value ? '!' : '#'}${String(request.number)}`;
  return `${gitlab.value ? 'Merge request' : 'Pull request'} ${reference}`;
}

function effectOnTask(request: LinkedRequest): string {
  if (!request.closes) {
    return request.merged
      ? 'Mentions the task: merged without closing it'
      : 'Mentions the task: merging it will not close it';
  }
  return request.merged ? 'Closed the task' : 'Closes the task when merged';
}

const requests = computed(() =>
  props.task.linkedChangeRequests.map((request) => ({
    url: request.url,
    title: request.title,
    merged: request.merged,
    closes: request.closes,
    label: label(request),
    effect: effectOnTask(request),
  })),
);
</script>

<template>
  <section
    v-if="requests.length > 0"
    class="flex flex-col gap-2 rounded-card border border-border bg-surface p-4"
    :aria-label="gitlab ? 'Merge requests' : 'Pull requests'"
    data-testid="linked-change-requests"
  >
    <h3 class="m-0 text-[13px] font-semibold text-text-secondary">
      {{ gitlab ? 'Merge requests' : 'Pull requests' }}
    </h3>
    <ul class="m-0 flex list-none flex-col gap-3 p-0 text-[13px]">
      <li
        v-for="request in requests"
        :key="request.url"
        class="flex flex-col gap-0.5"
        data-testid="linked-change-request"
        :data-merged="request.merged"
        :data-closes="request.closes"
      >
        <div class="flex flex-wrap items-baseline justify-between gap-x-2">
          <a
            :href="request.url"
            :title="request.url"
            target="_blank"
            rel="noopener noreferrer"
            class="break-all text-accent-text no-underline hover:underline"
            >{{ request.label }}</a
          >
          <span class="text-[12px] text-text-muted" data-testid="change-request-state">{{
            request.merged ? 'Merged' : 'Open'
          }}</span>
        </div>
        <span class="break-words text-text" data-testid="change-request-title">{{
          request.title
        }}</span>
        <span class="text-[12px] text-text-muted" data-testid="change-request-link">{{
          request.effect
        }}</span>
      </li>
    </ul>
  </section>
</template>
