<script setup lang="ts">
import { computed, useId } from 'vue';
import { RouterLink } from 'vue-router';
import AppPill from '../ui/AppPill.vue';
import { priorityOf, repoKey, statusOf, type BacklogItem } from '../backlog/backlog.js';
import { taskPath } from '../task/task.js';

/**
 * One backlog task of the sprint start (v1 `SprintTaskSelection` row): a checkbox, disabled when
 * the task cannot be selected, with the reasons in its tooltip and for screen readers. The title
 * opens the task in a new tab, so the selection being prepared stays as it is.
 */
const props = defineProps<{
  item: BacklogItem;
  selected: boolean;
  /** Why the task cannot be selected; empty when it can. */
  blockers: readonly string[];
  /** Display name of the repository, null to show `host/path`. */
  repoName?: string | null;
}>();
const emit = defineEmits<{ toggle: [on: boolean] }>();

const reasonsId = useId();
const disabled = computed(() => props.blockers.length > 0 && !props.selected);
const tooltip = computed(() => props.blockers.join('\n'));
const priority = computed(() => priorityOf(props.item.priority));
const status = computed(() => statusOf(props.item.status));
</script>

<template>
  <li
    class="rounded-card border bg-surface transition-colors"
    :class="[
      selected ? 'border-accent bg-accent-soft' : 'border-border hover:border-border-strong',
      disabled ? 'opacity-70' : '',
    ]"
    data-testid="candidate-row"
    :data-ref="item.ref"
    :data-selected="String(selected)"
  >
    <label
      class="flex flex-wrap items-center gap-x-3 gap-y-1.5 px-3 py-2"
      :class="disabled ? 'cursor-not-allowed' : 'cursor-pointer'"
      :title="tooltip || undefined"
      data-testid="candidate-label"
    >
      <input
        type="checkbox"
        class="size-4 accent-accent"
        :checked="selected"
        :disabled="disabled"
        :aria-describedby="blockers.length > 0 ? reasonsId : undefined"
        data-testid="candidate-checkbox"
        @change="emit('toggle', ($event.target as HTMLInputElement).checked)"
      />
      <AppPill :tone="priority.tone" class="w-16 justify-center" data-testid="candidate-priority">{{
        priority.label
      }}</AppPill>
      <span class="flex min-w-40 flex-1 flex-col">
        <RouterLink
          :to="taskPath(item.ref)"
          target="_blank"
          rel="noopener"
          class="truncate font-semibold text-text no-underline hover:underline"
          data-testid="candidate-title"
          >{{ item.title }}</RouterLink
        >
        <span class="text-[11px] text-text-muted"
          >{{ repoName ?? repoKey(item.repo) }} #{{ item.number }}</span
        >
      </span>
      <span class="flex flex-wrap items-center gap-1">
        <AppPill v-if="item.type !== null" tone="violet">{{ item.type }}</AppPill>
        <AppPill v-else tone="neutral">No type</AppPill>
        <AppPill :tone="status.tone">{{ status.label }}</AppPill>
        <AppPill v-if="item.ready" tone="success" data-testid="candidate-ready">Ready</AppPill>
        <AppPill v-else tone="neutral" data-testid="candidate-not-ready">Not ready</AppPill>
        <AppPill v-if="item.blocked" tone="danger">Blocked</AppPill>
        <AppPill v-if="item.nextSprint" tone="aqua" data-testid="candidate-next-sprint"
          >Next sprint</AppPill
        >
      </span>
      <span
        class="ml-auto w-14 text-center text-xs font-semibold text-text-secondary"
        title="Story points"
        data-testid="candidate-estimate"
      >
        <template v-if="item.estimate !== null"
          >{{ item.estimate }}
          <span class="font-normal text-text-muted">{{
            item.estimate === 1 ? 'pt' : 'pts'
          }}</span></template
        >
        <span v-else class="font-normal text-text-muted">-</span>
      </span>
    </label>
    <ul v-if="blockers.length > 0" :id="reasonsId" class="sr-only" data-testid="candidate-blockers">
      <li v-for="(blocker, index) in blockers" :key="index">{{ blocker }}</li>
    </ul>
  </li>
</template>
