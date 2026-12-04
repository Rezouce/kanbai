<script setup lang="ts">
import { nextTick, ref } from 'vue';
import { useApi } from '../../composables/useApi.js';
import AppButton from '../ui/AppButton.vue';
import AppIcon from '../ui/AppIcon.vue';
import AppPill from '../ui/AppPill.vue';
import ErrorBanner from '../ui/ErrorBanner.vue';
import { useRepoNames } from '../../composables/useRepoNames.js';
import {
  STATUS_LABELS,
  STATUS_TONES,
  forgeLinkLabel,
  taskEndpoint,
  taskParam,
  type TaskBody,
  type TaskDetail,
} from './task.js';

/**
 * Header of the task detail: repository, number, title (editable), link to the forge, status and
 * the Ready, Blocked and Needs attention badges, with the anomalies listed under them.
 */
const props = defineProps<{ task: TaskDetail }>();
const emit = defineEmits<{ updated: [body: TaskBody] }>();
const { repoLabel } = useRepoNames();

const { send, loading, error } = useApi();
const editing = ref(false);
const draft = ref('');
const input = ref<HTMLInputElement | null>(null);

/** The title as the input opened: the server refuses it when the forge changed it since. */
let baseTitle = '';

function edit(): void {
  draft.value = props.task.title;
  baseTitle = props.task.title;
  error.value = null;
  editing.value = true;
  void nextTick(() => input.value?.focus());
}

async function save(): Promise<void> {
  if (draft.value === baseTitle) {
    editing.value = false;
    return;
  }
  try {
    const title = draft.value;
    const body = await send((api) =>
      taskEndpoint(api).$patch({
        param: taskParam(props.task),
        json: { title, base: { title: baseTitle } },
      }),
    );
    editing.value = false;
    emit('updated', body);
  } catch {
    // Shown by the error banner, the input stays open.
  }
}
</script>

<template>
  <header class="flex flex-col gap-2" data-testid="task-header">
    <div class="flex flex-wrap items-center gap-2 text-[12px] text-text-muted">
      <span data-testid="task-repo">{{ repoLabel(task.repo) }}</span>
      <span aria-hidden="true">·</span>
      <span data-testid="task-number">#{{ task.number }}</span>
      <a
        :href="task.url"
        target="_blank"
        rel="noopener noreferrer"
        class="ml-auto inline-flex items-center gap-1 text-accent-text no-underline hover:underline"
        data-testid="task-forge-link"
      >
        <AppIcon :name="task.repo.forge" :size="13" />
        {{ forgeLinkLabel(task.repo) }}
        <AppIcon name="external" :size="13" />
      </a>
    </div>

    <form
      v-if="editing"
      class="flex flex-wrap items-center gap-2"
      data-testid="title-form"
      @submit.prevent="save"
      @keydown.esc="editing = false"
    >
      <input
        ref="input"
        v-model="draft"
        type="text"
        aria-label="Title"
        class="min-h-9 min-w-0 flex-1 rounded-control border border-border-strong bg-surface px-2.5 text-lg font-semibold text-text"
        data-testid="title-input"
      />
      <AppButton type="submit" variant="primary" :disabled="loading" data-testid="title-save">
        Save
      </AppButton>
      <AppButton :disabled="loading" data-testid="title-cancel" @click="editing = false">
        Cancel
      </AppButton>
    </form>
    <div v-else class="flex items-start gap-2">
      <h2 class="m-0 flex-1 text-[22px] leading-tight font-semibold" data-testid="task-title">
        {{ task.title }}
      </h2>
      <AppButton
        variant="ghost"
        size="sm"
        icon="edit"
        aria-label="Edit the title"
        data-testid="title-edit"
        @click="edit"
      />
    </div>
    <ErrorBanner v-if="error" :error="error" title="The title was not saved." />

    <div class="flex flex-wrap items-center gap-1.5" data-testid="task-badges">
      <AppPill
        :tone="STATUS_TONES[task.status]"
        data-testid="task-status"
        :data-status="task.status"
      >
        {{ STATUS_LABELS[task.status] }}
      </AppPill>
      <AppPill v-if="task.paused" tone="warning" data-testid="badge-paused">
        <AppIcon name="pause" :size="11" /> Paused
      </AppPill>
      <AppPill v-if="task.ready" tone="success" data-testid="badge-ready">Ready</AppPill>
      <AppPill v-if="task.blocked" tone="danger" data-testid="badge-blocked">
        <AppIcon name="lock" :size="11" /> Blocked
      </AppPill>
      <AppPill v-if="task.anomalies.length > 0" tone="warning" data-testid="badge-attention">
        <AppIcon name="alert" :size="11" /> Needs attention
      </AppPill>
    </div>
    <ul
      v-if="task.anomalies.length > 0"
      class="m-0 flex list-none flex-col gap-0.5 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
      aria-label="Anomalies"
      data-testid="anomalies"
    >
      <li v-for="anomaly in task.anomalies" :key="anomaly.code" :data-code="anomaly.code">
        {{ anomaly.message }}
      </li>
    </ul>
  </header>
</template>
