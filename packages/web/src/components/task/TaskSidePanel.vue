<script setup lang="ts">
import { computed, ref, shallowRef, watch } from 'vue';
import { useApi, type ApiResponse } from '../../composables/useApi.js';
import { createWriteQueue, useOptimisticField } from '../../composables/useOptimisticField.js';
import { ApiError, type ApiClient } from '../../api.js';
import { parseDecimal } from '../../decimal.js';
import AppButton from '../ui/AppButton.vue';
import AppIcon from '../ui/AppIcon.vue';
import ErrorBanner from '../ui/ErrorBanner.vue';
import LoginCombobox from './LoginCombobox.vue';
import SaveStatus from '../ui/SaveStatus.vue';
import UserAvatar from '../ui/UserAvatar.vue';
import {
  PRIORITIES,
  PRIORITY_LABELS,
  forgeLinkLabel,
  formatDateTime,
  taskEndpoint,
  taskParam,
  type ForgeUser,
  type Priority,
  type TaskBody,
  type TaskDetail,
} from './task.js';

/**
 * Side panel of the task detail: type, team (in a repository shared by several teams), priority,
 * story points, assignee, milestone and approvals.
 * A field shows its new value at once and is written meanwhile: a spinner in the field while the
 * forge is written, a check for two seconds once done, or a cross and the old value back when the
 * write fails (the reason shows under the panel). Story points are written when the field loses
 * the focus or on Enter. The approvals card adds or removes the current user's 👍 and reads the
 * approvals again from the forge.
 */
const props = defineProps<{
  task: TaskDetail;
  /** Type keys of the repository's `.kanbai.yaml`. */
  types: readonly string[];
  /** Team keys of the repository's `.kanbai.yaml`, null when it declares none: no team field. */
  teams?: readonly string[] | null;
  /** Login of the current user on the task's host, null when unknown. */
  me: string | null;
}>();
const emit = defineEmits<{ updated: [body: TaskBody] }>();

const { send } = useApi();
const error = shallowRef<ApiError | null>(null);

async function write(request: (api: ApiClient) => Promise<ApiResponse<TaskBody>>): Promise<void> {
  error.value = null;
  try {
    emit('updated', await send(request));
  } catch (failure) {
    error.value = ApiError.from(failure);
    throw failure;
  }
}

// The fields write one after the other: the answer to the last write, read after every other
// write, is the one shown.
const queue = createWriteQueue();

const type = useOptimisticField(
  () => props.task.type,
  (value: string | null) =>
    write((api) =>
      taskEndpoint(api).type.$put({ param: taskParam(props.task), json: { type: value ?? '' } }),
    ),
  { queue },
);

const team = useOptimisticField(
  () => props.task.team,
  (value: string | null) =>
    write((api) =>
      taskEndpoint(api).team.$put({ param: taskParam(props.task), json: { team: value ?? '' } }),
    ),
  { queue },
);

const priority = useOptimisticField(
  () => props.task.priority,
  (value: Priority) =>
    write((api) =>
      taskEndpoint(api).priority.$put({ param: taskParam(props.task), json: { priority: value } }),
    ),
  { queue },
);

const storyPoints = useOptimisticField(
  () => props.task.estimate,
  (value: number | null) =>
    write((api) =>
      taskEndpoint(api)['story-points'].$put({
        param: taskParam(props.task),
        json: { storyPoints: value },
      }),
    ),
  { queue },
);

const assignee = useOptimisticField(
  () => props.task.assignee?.login ?? null,
  (login: string | null) =>
    write((api) =>
      taskEndpoint(api).assign.$post({ param: taskParam(props.task), json: { login } }),
    ),
  {
    // Logins are case-insensitive on both forges, and the forge answers its own spelling.
    equals: (a, b) => a?.toLowerCase() === b?.toLowerCase(),
    queue,
  },
);

/** The repository's types, plus the task's own when `.kanbai.yaml` does not list it. */
const typeOptions = computed(() => {
  const current = type.value.value;
  return current === null || props.types.includes(current)
    ? props.types
    : [...props.types, current];
});

/** The repository's teams, plus the task's own when `.kanbai.yaml` does not declare it. */
const teamOptions = computed(() => {
  const teams = props.teams ?? [];
  const current = team.value.value;
  return current === null || teams.includes(current) ? teams : [...teams, current];
});

const pointsText = ref('');
watch(
  () => storyPoints.value.value,
  (estimate) => (pointsText.value = estimate === null ? '' : String(estimate)),
  { immediate: true },
);

function commitStoryPoints(): void {
  const text = pointsText.value.trim();
  const value = parseDecimal(text);
  if (text !== '' && value === undefined) {
    error.value = new ApiError(0, 'invalid-story-points', `"${text}" is not a number.`);
    pointsText.value = storyPoints.value.value === null ? '' : String(storyPoints.value.value);
    return;
  }
  // A negative value is sent as is: the server explains the refusal.
  void storyPoints.set(value ?? null);
}

const onSelect = (event: Event): string => (event.target as HTMLSelectElement).value;

// Assignee.
const login = ref('');
const candidates = shallowRef<readonly ForgeUser[]>([]);
let candidatesRequested = false;

/** Loads the users the forge lets assign, once, the first time the login field gets the focus. */
async function loadCandidates(): Promise<void> {
  if (candidatesRequested) return;
  candidatesRequested = true;
  try {
    const body = await send((api) =>
      taskEndpoint(api).assignees.$get({ param: taskParam(props.task) }),
    );
    candidates.value = body.users;
  } catch {
    // Autocompletion is a convenience: the login can still be typed.
    candidatesRequested = false;
  }
}

function assignTo(to: string): void {
  void assignee.set(to);
  login.value = '';
}

function assignLogin(): void {
  const to = login.value.trim();
  if (to !== '') assignTo(to);
}

const assignedUser = computed<ForgeUser | null>(() => {
  const current = assignee.value.value;
  if (current === null) return null;
  if (props.task.assignee?.login === current) return props.task.assignee;
  return candidates.value.find((user) => user.login === current) ?? null;
});
const assignedToMe = computed(() => props.me !== null && assignee.value.value === props.me);

// Approvals.
const approvalsLabel = computed(() => {
  const { valid, required } = props.task.approvals;
  return `${String(valid)} / ${required === null ? '-' : String(required)}`;
});
/** Whether the current user's 👍 counts: then the button withdraws it, else it approves. */
const myApproval = computed<'valid' | 'stale' | null>(() => {
  const me = props.me?.toLowerCase();
  if (me === undefined) return null;
  if (props.task.approvers.valid.some((r) => r.user.toLowerCase() === me)) return 'valid';
  if (props.task.approvers.stale.some((r) => r.user.toLowerCase() === me)) return 'stale';
  return null;
});
const approving = ref(false);
const refreshing = ref(false);

/** Adds the 👍 of the current user; the server gives again a 👍 that no longer counts. */
async function approve(): Promise<void> {
  approving.value = true;
  try {
    await write((api) => taskEndpoint(api).approval.$post({ param: taskParam(props.task) }));
  } catch {
    // Shown by the error banner.
  } finally {
    approving.value = false;
  }
}

async function withdraw(): Promise<void> {
  approving.value = true;
  try {
    await write((api) => taskEndpoint(api).approval.$delete({ param: taskParam(props.task) }));
  } catch {
    // Shown by the error banner.
  } finally {
    approving.value = false;
  }
}

async function refreshApprovals(): Promise<void> {
  refreshing.value = true;
  try {
    await write((api) => taskEndpoint(api).refresh.$post({ param: taskParam(props.task) }));
  } catch {
    // Shown by the error banner.
  } finally {
    refreshing.value = false;
  }
}

/** Where the required number comes from: the type's rule in the repository's `.kanbai.yaml`. */
const requirementSource = computed(() => {
  const { required } = props.task.approvals;
  if (required === null || props.task.type === null) return null;
  return `${props.task.type} requires ${String(required)} approval${required === 1 ? '' : 's'} in the .kanbai.yaml of ${props.task.repo.path}.`;
});

const fieldClass =
  'min-h-8 w-full rounded-control border border-border-strong bg-surface px-2 text-[13px] text-text';
</script>

<template>
  <aside class="flex flex-col gap-4" data-testid="task-side-panel">
    <section class="flex flex-col gap-3 rounded-card border border-border bg-surface p-4">
      <h3 class="m-0 text-[13px] font-semibold text-text-secondary">Details</h3>
      <label class="flex flex-col gap-1 text-[12px] text-text-muted">
        Type
        <span class="relative flex items-center">
          <select
            :value="type.value.value ?? ''"
            :class="[fieldClass, 'pr-12']"
            data-testid="field-type"
            @change="type.set(onSelect($event))"
          >
            <option v-if="type.value.value === null" value="" disabled>No single type</option>
            <option v-for="key in typeOptions" :key="key" :value="key">
              {{ key }}{{ types.includes(key) ? '' : ' (unknown)' }}
            </option>
          </select>
          <SaveStatus
            :state="type.state.value"
            class="pointer-events-none absolute right-7"
            data-testid="field-type-status"
          />
        </span>
      </label>
      <label v-if="teams != null" class="flex flex-col gap-1 text-[12px] text-text-muted">
        Team
        <span class="relative flex items-center">
          <select
            :value="team.value.value ?? ''"
            :class="[fieldClass, 'pr-12']"
            data-testid="field-team"
            @change="team.set(onSelect($event))"
          >
            <option v-if="team.value.value === null" value="" disabled>No single team</option>
            <option v-for="key in teamOptions" :key="key" :value="key">
              {{ key }}{{ teams.includes(key) ? '' : ' (unknown)' }}
            </option>
          </select>
          <SaveStatus
            :state="team.state.value"
            class="pointer-events-none absolute right-7"
            data-testid="field-team-status"
          />
        </span>
      </label>
      <label class="flex flex-col gap-1 text-[12px] text-text-muted">
        Priority
        <span class="relative flex items-center">
          <select
            :value="priority.value.value"
            :class="[fieldClass, 'pr-12']"
            data-testid="field-priority"
            @change="priority.set(onSelect($event) as Priority)"
          >
            <option v-for="key in PRIORITIES" :key="key" :value="key">
              {{ PRIORITY_LABELS[key] }}
            </option>
          </select>
          <SaveStatus
            :state="priority.state.value"
            class="pointer-events-none absolute right-7"
            data-testid="field-priority-status"
          />
        </span>
      </label>
      <label class="flex flex-col gap-1 text-[12px] text-text-muted">
        Story points
        <span class="relative flex items-center">
          <input
            v-model="pointsText"
            type="text"
            inputmode="decimal"
            placeholder="None"
            :class="[fieldClass, 'px-2.5 pr-8']"
            data-testid="field-story-points"
            @change="commitStoryPoints"
            @keydown.enter="($event.target as HTMLInputElement).blur()"
          />
          <SaveStatus
            :state="storyPoints.state.value"
            class="pointer-events-none absolute right-2.5"
            data-testid="field-story-points-status"
          />
        </span>
      </label>

      <div class="flex flex-col gap-1.5 text-[12px] text-text-muted">
        <span>Assignee</span>
        <div
          v-if="assignee.value.value !== null"
          class="flex items-center gap-2 text-[13px] text-text"
          data-testid="assignee"
        >
          <UserAvatar v-if="assignedUser" :user="assignedUser" :size="24" />
          <span class="min-w-0 flex-1 truncate" data-testid="assignee-login">{{
            assignee.value.value
          }}</span>
          <SaveStatus :state="assignee.state.value" data-testid="assignee-status" />
          <AppButton
            size="sm"
            variant="ghost"
            icon="close"
            aria-label="Unassign"
            title="Unassign"
            data-testid="unassign"
            @click="assignee.set(null)"
          />
        </div>
        <span v-else class="flex items-center gap-2 text-[13px] text-text-secondary">
          <span class="flex-1" data-testid="assignee">Unassigned</span>
          <SaveStatus :state="assignee.state.value" data-testid="assignee-status" />
        </span>
        <form class="flex gap-1.5" data-testid="assign-form" @submit.prevent="assignLogin">
          <LoginCombobox
            v-model="login"
            :users="candidates"
            aria-label="Assign to login"
            placeholder="Login"
            data-testid="assign-login"
            @focus="loadCandidates"
            @pick="assignTo"
          />
          <AppButton type="submit" size="sm" :disabled="login.trim() === ''">Assign</AppButton>
          <AppButton
            v-if="me !== null && !assignedToMe"
            size="sm"
            data-testid="assign-me"
            @click="assignee.set(me)"
          >
            Assign me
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
      <div class="flex items-center justify-between gap-2">
        <h3 class="m-0 flex-1 text-[13px] font-semibold text-text-secondary">Approvals</h3>
        <span class="text-[13px] font-semibold" data-testid="approvals-count">
          {{ approvalsLabel }}
        </span>
        <AppButton
          size="sm"
          variant="ghost"
          icon="refresh"
          aria-label="Read the approvals again from the forge"
          title="Read the approvals again from the forge"
          :disabled="refreshing"
          :class="refreshing ? 'animate-pulse' : ''"
          data-testid="approvals-refresh"
          @click="refreshApprovals"
        />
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
          points: these no longer count. Approve to count again.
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
      <p
        v-if="requirementSource"
        class="m-0 text-[11px] text-text-muted"
        data-testid="approvals-source"
      >
        {{ requirementSource }}
      </p>
      <div class="flex flex-wrap items-center gap-2">
        <AppButton
          v-if="myApproval === 'valid'"
          size="sm"
          :disabled="approving"
          data-testid="withdraw-approval"
          @click="withdraw"
        >
          Withdraw my 👍
        </AppButton>
        <AppButton
          v-else
          size="sm"
          variant="primary"
          :disabled="approving"
          data-testid="approve"
          @click="approve"
        >
          Approve 👍
        </AppButton>
        <a
          :href="task.url"
          target="_blank"
          rel="noopener noreferrer"
          class="inline-flex items-center gap-1 text-[12px] text-accent-text no-underline hover:underline"
          data-testid="approve-link"
        >
          {{ forgeLinkLabel(task.repo) }}
          <AppIcon name="external" :size="12" />
        </a>
      </div>
    </section>
  </aside>
</template>
