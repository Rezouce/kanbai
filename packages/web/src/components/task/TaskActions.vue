<script setup lang="ts">
import { computed, ref } from 'vue';
import { z } from 'zod';
import { ApiError } from '../../api.js';
import { useApi } from '../../composables/useApi.js';
import AppButton from '../ui/AppButton.vue';
import AppDialog from '../ui/AppDialog.vue';
import ConfirmDialog from '../ui/ConfirmDialog.vue';
import ErrorBanner from '../ui/ErrorBanner.vue';
import { isBlank } from '../../markdown/dod.js';
import { sprintTitle, taskBody } from '../sprint/sprint.js';
import { taskEndpoint, taskParam, type TaskBody, type TaskDetail } from './task.js';

/**
 * Workflow actions of a task. The forge is the authority, so nothing is refused here: the buttons
 * offered follow the status, and the server's refusals are shown as they come. A task in progress
 * can be paused, which stops its time tracking, and resumed. Start on a task
 * assigned to someone else asks whether to take it over or keep that assignee. Block and Abandon
 * ask for a reason. When a sprint is active, an open task that is not in it can be added to it (as
 * Not planned).
 */
const props = defineProps<{
  task: TaskDetail;
  /** Login of the current user on the task's host, null when unknown. */
  me: string | null;
  /** Number of the active sprint, null when none or not known. */
  activeSprint?: number | null;
  /** Team of the active sprint, null for a sprint without team. */
  activeSprintTeam?: string | null;
}>();
const emit = defineEmits<{ updated: [body: TaskBody] }>();

const { send, loading, error } = useApi();
/** Block and Abandon show their refusals in their own dialog, not on the page. */
const dialogs = useApi();

const open = computed(() => props.task.status === 'todo' || props.task.status === 'in-progress');
const blockReason = ref('');
const abandonReason = ref('');

/** Logins the task is assigned to, when starting it would take it over. */
const takeOverFrom = ref<readonly string[] | null>(null);
const takeOverError = ref<ApiError | null>(null);

const ABANDON_CONSEQUENCES = [
  'KanbAI posts the reason as a comment, adds the abandoned label and closes the issue as not planned.',
  'Reopen brings it back to the backlog.',
];

const assigneesSchema = z.object({ assignees: z.array(z.object({ login: z.string() })) });

async function run(request: Parameters<typeof send<TaskBody>>[0]): Promise<void> {
  try {
    emit('updated', await send(request));
  } catch {
    // Shown by the error banner.
  }
}

async function start(): Promise<void> {
  const assignee = props.task.assignee;
  if (
    assignee !== null &&
    props.me !== null &&
    assignee.login.toLowerCase() !== props.me.toLowerCase()
  ) {
    error.value = null;
    takeOverError.value = null;
    takeOverFrom.value = [assignee.login];
    return;
  }
  try {
    emit(
      'updated',
      await send((api) =>
        taskEndpoint(api).start.$post({ param: taskParam(props.task), json: {} }),
      ),
    );
  } catch (failure) {
    // Assigned on the forge since the page was read: ask, as when it was known.
    if (failure instanceof ApiError && failure.code === 'assigned-to-someone-else') {
      const details = assigneesSchema.safeParse(failure.details);
      error.value = null;
      takeOverError.value = null;
      takeOverFrom.value = details.success ? details.data.assignees.map((a) => a.login) : [];
    }
  }
}

/** Starts the task assigned to someone else: assigned to the current user, or as it is. */
async function startAssigned(choice: 'take-over' | 'keep'): Promise<void> {
  takeOverError.value = null;
  const json = choice === 'take-over' ? { takeOver: true } : { keepAssignee: true };
  try {
    const body = await send((api) =>
      taskEndpoint(api).start.$post({ param: taskParam(props.task), json }),
    );
    takeOverFrom.value = null;
    emit('updated', body);
  } catch (failure) {
    error.value = null;
    takeOverError.value = ApiError.from(failure);
  }
}

async function block(): Promise<void> {
  const reason = blockReason.value;
  emit(
    'updated',
    await dialogs.send((api) =>
      taskEndpoint(api).block.$post({ param: taskParam(props.task), json: { reason } }),
    ),
  );
  blockReason.value = '';
}

async function abandon(): Promise<void> {
  const reason = abandonReason.value;
  emit(
    'updated',
    await dialogs.send((api) =>
      taskEndpoint(api).abandon.$post({ param: taskParam(props.task), json: { reason } }),
    ),
  );
  abandonReason.value = '';
}

/** Work starts on tasks of the active sprint only: Start is offered for those. */
const inActiveSprint = computed(
  () =>
    props.activeSprint !== null &&
    props.activeSprint !== undefined &&
    props.task.milestone === sprintTitle(props.activeSprint, props.activeSprintTeam ?? null),
);

const canAddToSprint = computed(
  () =>
    open.value &&
    props.activeSprint !== null &&
    props.activeSprint !== undefined &&
    props.task.milestone !== sprintTitle(props.activeSprint, props.activeSprintTeam ?? null),
);

async function addToSprint(): Promise<void> {
  try {
    const { task, warnings } = await send((api) =>
      api.api.sprints.active.tasks.$post({ json: taskBody(props.task) }),
    );
    emit('updated', { task, warnings });
  } catch {
    // Shown by the error banner.
  }
}

const takeOverNames = computed(() => {
  const logins = takeOverFrom.value ?? [];
  return logins.length === 0 ? 'someone else' : logins.join(', ');
});
</script>

<template>
  <section class="flex flex-col gap-2" aria-label="Actions" data-testid="task-actions">
    <div class="flex flex-wrap items-center gap-2">
      <AppButton
        v-if="task.status === 'todo' && inActiveSprint"
        variant="primary"
        :disabled="loading"
        data-testid="action-start"
        @click="start"
      >
        Start
      </AppButton>
      <AppButton
        v-if="task.status === 'in-progress' && !task.paused"
        icon="pause"
        :disabled="loading"
        data-testid="action-pause"
        @click="run((api) => taskEndpoint(api).pause.$post({ param: taskParam(task) }))"
      >
        Pause
      </AppButton>
      <AppButton
        v-if="task.paused"
        variant="primary"
        icon="play"
        :disabled="loading"
        data-testid="action-resume"
        @click="run((api) => taskEndpoint(api).resume.$post({ param: taskParam(task) }))"
      >
        Resume
      </AppButton>
      <AppButton
        v-if="task.status === 'in-progress'"
        :disabled="loading"
        data-testid="action-todo"
        @click="run((api) => taskEndpoint(api).todo.$post({ param: taskParam(task) }))"
      >
        Back to To do
      </AppButton>
      <AppButton
        v-if="canAddToSprint && activeSprint"
        icon="sprints"
        :disabled="loading"
        data-testid="action-add-to-sprint"
        @click="addToSprint"
      >
        Add to active sprint ({{ sprintTitle(activeSprint, activeSprintTeam ?? null) }})
      </AppButton>
      <AppButton
        v-if="!open"
        icon="restore"
        :disabled="loading"
        data-testid="action-reopen"
        @click="run((api) => taskEndpoint(api).reopen.$post({ param: taskParam(task) }))"
      >
        Reopen
      </AppButton>
      <AppButton
        v-if="task.blocked"
        :disabled="loading"
        data-testid="action-unblock"
        @click="run((api) => taskEndpoint(api).unblock.$post({ param: taskParam(task) }))"
      >
        Unblock
      </AppButton>
      <span v-else-if="open" data-testid="action-block">
        <ConfirmDialog
          trigger-label="Block"
          trigger-icon="lock"
          :trigger-disabled="loading || dialogs.loading.value"
          :title="`Block ${task.ref}?`"
          :consequences="['KanbAI posts the reason as a comment and adds the blocked label.']"
          confirm-label="Block"
          :confirm-disabled="isBlank(blockReason)"
          :action="block"
        >
          <label class="flex flex-col gap-1 text-[13px] font-medium">
            Reason (required)
            <input
              v-model="blockReason"
              type="text"
              class="min-h-8 rounded-control border border-border-strong bg-surface px-2.5 text-[13px] font-normal text-text"
              data-testid="block-reason"
            />
          </label>
        </ConfirmDialog>
      </span>
      <span v-if="open" data-testid="action-abandon">
        <ConfirmDialog
          trigger-label="Abandon"
          trigger-variant="danger"
          trigger-icon="archive"
          :trigger-disabled="loading || dialogs.loading.value"
          :title="`Abandon ${task.ref}?`"
          :consequences="ABANDON_CONSEQUENCES"
          confirm-label="Abandon"
          :confirm-disabled="isBlank(abandonReason)"
          :action="abandon"
        >
          <label class="flex flex-col gap-1 text-[13px] font-medium">
            Reason (required)
            <textarea
              v-model="abandonReason"
              rows="3"
              class="rounded-control border border-border-strong bg-surface px-2.5 py-1.5 text-[13px] font-normal text-text"
              data-testid="abandon-reason"
            />
          </label>
        </ConfirmDialog>
      </span>
    </div>
    <ErrorBanner v-if="error && takeOverFrom === null" :error="error" title="Not done." />

    <AppDialog
      :open="takeOverFrom !== null"
      :title="`Start ${task.ref}`"
      :dismissible="!loading"
      @close="takeOverFrom = null"
    >
      <p class="m-0 text-[13px] text-text-secondary" data-testid="take-over-message">
        {{ task.ref }} is assigned to {{ takeOverNames }}. Take it over (you become the only
        assignee), or keep the current assignee?
      </p>
      <ErrorBanner v-if="takeOverError" :error="takeOverError" />
      <template #actions>
        <AppButton :disabled="loading" data-testid="take-over-cancel" @click="takeOverFrom = null">
          Cancel
        </AppButton>
        <AppButton :disabled="loading" data-testid="take-over-keep" @click="startAssigned('keep')">
          Keep assignee and start
        </AppButton>
        <AppButton
          variant="primary"
          :disabled="loading"
          data-testid="take-over-confirm"
          @click="startAssigned('take-over')"
        >
          Take over and start
        </AppButton>
      </template>
    </AppDialog>
  </section>
</template>
