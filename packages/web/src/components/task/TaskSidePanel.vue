<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useApi, type ApiResponse } from '../../composables/useApi.js';
import { ApiError, type ApiClient } from '../../api.js';
import AppButton from '../ui/AppButton.vue';
import AppIcon from '../ui/AppIcon.vue';
import ErrorBanner from '../ui/ErrorBanner.vue';
import UserAvatar from '../ui/UserAvatar.vue';
import {
  PRIORITIES,
  PRIORITY_LABELS,
  formatDateTime,
  taskEndpoint,
  taskParam,
  type Priority,
  type TaskBody,
  type TaskDetail,
} from './task.js';

/**
 * Side panel of the task detail: type, priority, story points, assignee, milestone and approvals.
 * Each field is written as soon as it changes; a refusal shows under the panel.
 */
const props = defineProps<{
  task: TaskDetail;
  /** Type keys of the repository's `.kanbai.yaml`. */
  types: readonly string[];
  /** Login of the current user on the task's host, null when unknown. */
  me: string | null;
}>();
const emit = defineEmits<{ updated: [body: TaskBody] }>();

const { send, loading, error } = useApi();

const storyPoints = ref('');
const login = ref('');
watch(
  () => props.task.estimate,
  (estimate) => (storyPoints.value = estimate === null ? '' : String(estimate)),
  { immediate: true },
);

/** The repository's types, plus the task's own when `.kanbai.yaml` does not list it. */
const typeOptions = computed(() => {
  const type = props.task.type;
  return type === null || props.types.includes(type) ? props.types : [...props.types, type];
});

async function write(request: (api: ApiClient) => Promise<ApiResponse<TaskBody>>): Promise<void> {
  try {
    emit('updated', await send(request));
  } catch {
    // Shown by the error banner.
  }
}

function setType(event: Event): void {
  const type = (event.target as HTMLSelectElement).value;
  if (type === '' || type === props.task.type) return;
  void write((api) =>
    taskEndpoint(api).type.$put({ param: taskParam(props.task), json: { type } }),
  );
}

function setPriority(event: Event): void {
  const priority = (event.target as HTMLSelectElement).value as Priority;
  if (priority === props.task.priority) return;
  void write((api) =>
    taskEndpoint(api).priority.$put({ param: taskParam(props.task), json: { priority } }),
  );
}

function saveStoryPoints(): void {
  const text = storyPoints.value.trim();
  // A decimal number, `.` or `,` as separator: `Number` alone would take `Infinity` or `0x10`.
  if (text !== '' && !/^-?\d+(?:[.,]\d+)?$/.test(text)) {
    error.value = new ApiError(0, 'invalid-story-points', `"${text}" is not a number.`);
    return;
  }
  const value = text === '' ? null : Number(text.replace(',', '.'));
  if (value === props.task.estimate) return;
  // A negative value is sent as is: the server explains the refusal.
  void write((api) =>
    taskEndpoint(api)['story-points'].$put({
      param: taskParam(props.task),
      json: { storyPoints: value },
    }),
  );
}

function assign(to: string | null): void {
  void write((api) =>
    taskEndpoint(api).assign.$post({ param: taskParam(props.task), json: { login: to } }),
  );
}

function assignLogin(): void {
  const to = login.value.trim();
  if (to === '') return;
  assign(to);
  login.value = '';
}

const assignedToMe = computed(() => props.me !== null && props.task.assignee?.login === props.me);
const approvalsLabel = computed(() => {
  const { valid, required } = props.task.approvals;
  return `${String(valid)} / ${required === null ? '-' : String(required)}`;
});
</script>

<template>
  <aside class="flex flex-col gap-4" data-testid="task-side-panel">
    <section class="flex flex-col gap-3 rounded-card border border-border bg-surface p-4">
      <h3 class="m-0 text-[13px] font-semibold text-text-secondary">Details</h3>
      <label class="flex flex-col gap-1 text-[12px] text-text-muted">
        Type
        <select
          :value="task.type ?? ''"
          :disabled="loading"
          class="min-h-8 rounded-control border border-border-strong bg-surface px-2 text-[13px] text-text"
          data-testid="field-type"
          @change="setType"
        >
          <option v-if="task.type === null" value="" disabled>No single type</option>
          <option v-for="key in typeOptions" :key="key" :value="key">
            {{ key }}{{ types.includes(key) ? '' : ' (unknown)' }}
          </option>
        </select>
      </label>
      <label class="flex flex-col gap-1 text-[12px] text-text-muted">
        Priority
        <select
          :value="task.priority"
          :disabled="loading"
          class="min-h-8 rounded-control border border-border-strong bg-surface px-2 text-[13px] text-text"
          data-testid="field-priority"
          @change="setPriority"
        >
          <option v-for="key in PRIORITIES" :key="key" :value="key">
            {{ PRIORITY_LABELS[key] }}
          </option>
        </select>
      </label>
      <form
        class="flex flex-col gap-1 text-[12px] text-text-muted"
        data-testid="story-points-form"
        @submit.prevent="saveStoryPoints"
      >
        <label for="task-story-points">Story points</label>
        <div class="flex gap-1.5">
          <input
            id="task-story-points"
            v-model="storyPoints"
            type="text"
            inputmode="decimal"
            placeholder="None"
            class="min-h-8 min-w-0 flex-1 rounded-control border border-border-strong bg-surface px-2.5 text-[13px] text-text"
            data-testid="field-story-points"
          />
          <AppButton type="submit" size="sm" :disabled="loading" data-testid="story-points-save">
            Save
          </AppButton>
        </div>
      </form>

      <div class="flex flex-col gap-1.5 text-[12px] text-text-muted">
        <span>Assignee</span>
        <div
          v-if="task.assignee"
          class="flex items-center gap-2 text-[13px] text-text"
          data-testid="assignee"
        >
          <UserAvatar :user="task.assignee" :size="24" />
          <span class="min-w-0 flex-1 truncate" data-testid="assignee-login">{{
            task.assignee.login
          }}</span>
        </div>
        <span v-else class="text-[13px] text-text-secondary" data-testid="assignee"
          >Unassigned</span
        >
        <div class="flex flex-wrap gap-1.5">
          <AppButton
            v-if="me !== null && !assignedToMe"
            size="sm"
            :disabled="loading"
            data-testid="assign-me"
            @click="assign(me)"
          >
            Assign me
          </AppButton>
          <AppButton
            v-if="task.assignee"
            size="sm"
            variant="ghost"
            :disabled="loading"
            data-testid="unassign"
            @click="assign(null)"
          >
            Unassign
          </AppButton>
        </div>
        <form class="flex gap-1.5" data-testid="assign-form" @submit.prevent="assignLogin">
          <input
            v-model="login"
            type="text"
            aria-label="Assign to login"
            placeholder="Login"
            class="min-h-8 min-w-0 flex-1 rounded-control border border-border-strong bg-surface px-2.5 text-[13px] text-text"
            data-testid="assign-login"
          />
          <AppButton type="submit" size="sm" :disabled="loading || login.trim() === ''">
            Assign
          </AppButton>
        </form>
      </div>

      <div class="flex flex-col gap-1 text-[12px] text-text-muted">
        <span>Milestone</span>
        <span class="text-[13px] text-text" data-testid="milestone">{{
          task.milestone ?? '-'
        }}</span>
      </div>
    </section>

    <ErrorBanner v-if="error" :error="error" title="Not saved." />

    <section
      class="flex flex-col gap-2.5 rounded-card border border-border bg-surface p-4"
      data-testid="approvals"
    >
      <div class="flex items-center justify-between">
        <h3 class="m-0 text-[13px] font-semibold text-text-secondary">Approvals</h3>
        <span class="text-[13px] font-semibold" data-testid="approvals-count">
          {{ approvalsLabel }}
        </span>
      </div>
      <ul v-if="task.approvers.valid.length > 0" class="m-0 flex list-none flex-col gap-1 p-0">
        <li
          v-for="approver in task.approvers.valid"
          :key="approver.user"
          class="flex items-center justify-between gap-2 text-[13px]"
          data-testid="approver-valid"
        >
          <span>👍 {{ approver.user }}</span>
          <span class="text-[11px] text-text-muted">{{ formatDateTime(approver.createdAt) }}</span>
        </li>
      </ul>
      <p v-else class="m-0 text-[13px] text-text-muted">No valid approval yet.</p>
      <div v-if="task.approvers.stale.length > 0" class="flex flex-col gap-1">
        <ul class="m-0 flex list-none flex-col gap-1 p-0">
          <li
            v-for="approver in task.approvers.stale"
            :key="approver.user"
            class="flex items-center justify-between gap-2 text-[13px] text-text-muted line-through"
            data-testid="approver-stale"
          >
            <span>👍 {{ approver.user }}</span>
            <span class="text-[11px]">{{ formatDateTime(approver.createdAt) }}</span>
          </li>
        </ul>
        <p class="m-0 text-[12px] text-text-muted" data-testid="stale-explanation">
          Given before the last change of the title, description, Definition of Done or story
          points: these no longer count. Remove and add the 👍 again to approve.
        </p>
      </div>
      <ul
        v-if="!task.ready && task.readyReasons.length > 0"
        class="m-0 flex list-none flex-col gap-0.5 p-0 text-[12px] text-text-secondary"
        aria-label="Not ready because"
        data-testid="ready-reasons"
      >
        <li v-for="reason in task.readyReasons" :key="reason.code">{{ reason.message }}</li>
      </ul>
      <a
        :href="task.url"
        target="_blank"
        rel="noopener noreferrer"
        class="inline-flex items-center gap-1 text-[13px] text-accent-text no-underline hover:underline"
        data-testid="approve-link"
      >
        Approve by adding 👍 on the forge
        <AppIcon name="external" :size="13" />
      </a>
    </section>
  </aside>
</template>
