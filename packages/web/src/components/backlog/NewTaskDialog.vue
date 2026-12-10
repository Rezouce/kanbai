<script setup lang="ts">
import { computed, ref, shallowRef, useId, watch } from 'vue';
import { ApiError } from '../../api.js';
import { useApi } from '../../composables/useApi.js';
import { useTeam } from '../../composables/useTeam.js';
import { useUnsavedChanges } from '../../composables/useUnsavedChanges.js';
import { dodForCreation, type DodCriterion } from '../../markdown/dod.js';
import DodEditor from '../markdown/DodEditor.vue';
import MarkdownEditor from '../markdown/MarkdownEditor.vue';
import type { FollowedRepository, RepoRef } from '../repositories/repositories.js';
import AppButton from '../ui/AppButton.vue';
import AppDialog from '../ui/AppDialog.vue';
import LoginCombobox from '../task/LoginCombobox.vue';
import type { ForgeUser, TaskBody } from '../task/task.js';
import { PRIORITIES, parseStoryPoints, repoKey, type Priority } from './backlog.js';

/**
 * "New task" dialog: repository, type (from that repository's rules), priority, title, story
 * points, team (in a repository shared by several teams), assignee, description and Definition of
 * Done. The type is the first one of the repository until changed; the team is the user's when the
 * repository declares it. The assignee is optional: its field suggests the users of
 * `GET /api/repos/…/users` for the chosen repository, read on its first focus. A field the server refuses gets a red border, its reason in its tooltip and for screen
 * readers. Emits `created` with the new task.
 * With `sprint`, the task is created in the active sprint (`POST /api/sprints/active/tasks/new`),
 * as Not planned and without the Ready check. A task created but not added to the sprint
 * (`sprint-add-incomplete`) closes the dialog with `incomplete`: sending the form again would
 * create a second issue.
 */
const props = defineProps<{
  open: boolean;
  /** Followed repositories whose rules are valid: tasks can only be created there. */
  repos: readonly FollowedRepository[];
  /** Name of the active sprint the task is created in. Left out: the task goes to the backlog. */
  sprint?: string | null;
}>();
const emit = defineEmits<{
  close: [];
  created: [task: TaskBody['task']];
  incomplete: [error: ApiError];
}>();

type Field = 'repo' | 'type' | 'team' | 'priority' | 'title' | 'storyPoints' | 'assignee' | 'dod';

/** The field each refusal of `POST /api/tasks` and `POST /api/sprints/active/tasks/new` is about. */
const FIELD_OF: Readonly<Record<string, Field>> = {
  'not-followed': 'repo',
  'repo-not-found': 'repo',
  'missing-rules': 'repo',
  'invalid-rules': 'repo',
  'unknown-type': 'type',
  'unknown-team': 'team',
  'invalid-priority': 'priority',
  'invalid-title': 'title',
  'invalid-story-points': 'storyPoints',
  'missing-story-points': 'storyPoints',
  'other-team': 'team',
  'invalid-assignee': 'assignee',
  'dod-required': 'dod',
};

const { send, loading } = useApi();
const { team: myTeam } = useTeam();

const repo = ref('');
const type = ref('');
const team = ref('');
const priority = ref<Priority>('normal');
const title = ref('');
const storyPoints = ref('');
const assignee = ref('');
const description = ref('');
/** Files are being uploaded into the description: creating now would save their placeholders. */
const uploading = ref(false);
const dod = ref<DodCriterion[]>([]);
const errors = ref<Partial<Record<Field, string>>>({});
const formError = shallowRef<ApiError | null>(null);

/** An open dialog with something typed: leaving the screen or Refresh asks first. */
useUnsavedChanges(
  () =>
    props.open &&
    (title.value.trim() !== '' ||
      storyPoints.value.trim() !== '' ||
      assignee.value.trim() !== '' ||
      description.value.trim() !== '' ||
      dod.value.some((criterion) => criterion.text.trim() !== '')),
  { question: 'Discard the new task draft? It has not been saved.' },
);

const okRepos = computed(() => props.repos.filter((item) => item.rules.status === 'ok'));
const selectedRepo = computed(() =>
  okRepos.value.find((item) => repoKey(item.repo) === repo.value),
);
const typeRules = computed(() =>
  selectedRepo.value?.rules.status === 'ok' ? selectedRepo.value.rules.rules.types : {},
);
const types = computed(() => Object.keys(typeRules.value));
/** Teams of the selected repository, null when it declares none: no team field then. */
const teams = computed(() =>
  selectedRepo.value?.rules.status === 'ok' ? (selectedRepo.value.rules.rules.teams ?? null) : null,
);
/** The user's team when the repository declares it, else none. */
const defaultTeam = (): string => {
  const mine = myTeam.value ?? null;
  return mine !== null && (teams.value ?? []).includes(mine) ? mine : '';
};
const inSprint = computed(() => props.sprint !== undefined && props.sprint !== null);
const pointsRequired = computed(() => typeRules.value[type.value]?.storyPoints === 'required');

/**
 * Base URL of the description preview, for relative links: the issue does not exist yet, so the
 * project's issue list stands for it. The editor opens the files it uploaded under the project id
 * GitLab gave them.
 */
const previewBaseUrl = computed(() => {
  const target = selectedRepo.value?.repo;
  return target?.forge === 'gitlab' ? `https://${target.host}/${target.path}/-/issues` : undefined;
});

/** Files uploaded in this dialog: they belong to the project they were uploaded to. */
const uploads = ref<{ readonly repo: string; readonly name: string; readonly markdown: string }[]>(
  [],
);
/** Projects of files still in the description that another repository's task could not show. */
const uploadsElsewhere = computed(() => [
  ...new Set(
    uploads.value
      .filter((item) => item.repo !== repo.value && description.value.includes(item.markdown))
      .map((item) => item.name),
  ),
]);

function onUploaded(markdown: string, target: RepoRef): void {
  uploads.value = [
    ...uploads.value,
    { repo: repoKey(target), name: `${target.host}/${target.path}`, markdown },
  ];
}

/** Users the chosen repository's tasks can be assigned to, read on the first focus of the field. */
const assigneeLabel = useId();
const candidates = shallowRef<readonly ForgeUser[]>([]);
/** The repository `candidates` were read for, or are being read for. */
let candidatesOf: string | null = null;

async function loadCandidates(): Promise<void> {
  const target = selectedRepo.value;
  if (target === undefined) return;
  const key = repoKey(target.repo);
  if (candidatesOf === key) return;
  candidatesOf = key;
  try {
    const body = await send((api) =>
      api.api.repos[':host'][':path{.+}'].users.$get({
        param: { host: target.repo.host, path: target.repo.path },
      }),
    );
    if (candidatesOf === key) candidates.value = body.users;
  } catch {
    // Autocompletion is a convenience: the login can still be typed.
    if (candidatesOf === key) candidatesOf = null;
  }
}

function reset(): void {
  repo.value = okRepos.value.length === 1 ? repoKey(okRepos.value[0]!.repo) : '';
  type.value = types.value[0] ?? '';
  team.value = defaultTeam();
  priority.value = 'normal';
  title.value = '';
  storyPoints.value = '';
  assignee.value = '';
  candidates.value = [];
  candidatesOf = null;
  description.value = '';
  uploads.value = [];
  uploading.value = false;
  dod.value = [{ text: '', checked: false }];
  errors.value = {};
  formError.value = null;
}

watch(
  () => props.open,
  (open) => {
    if (open) reset();
  },
  { immediate: true },
);

// A type of another repository means nothing here, nor its users.
watch(repo, () => {
  candidates.value = [];
  candidatesOf = null;
  if (!types.value.includes(type.value)) type.value = types.value[0] ?? '';
  if (!(teams.value ?? []).includes(team.value)) team.value = defaultTeam();
});
// The user's team may answer after the dialog opened.
watch(myTeam, () => {
  if (team.value === '') team.value = defaultTeam();
});

async function submit(): Promise<void> {
  if (uploading.value) return;
  errors.value = {};
  formError.value = null;
  const target = selectedRepo.value;
  if (target === undefined) {
    errors.value = { repo: 'Choose a repository.' };
    return;
  }
  const points = parseStoryPoints(storyPoints.value);
  if (points === null) {
    errors.value = { storyPoints: 'Enter a number of story points, 0 or more, or leave it empty.' };
    return;
  }
  const json = {
    repo: { host: target.repo.host, path: target.repo.path },
    title: title.value,
    type: type.value,
    priority: priority.value,
    description: description.value,
    definitionOfDone: dodForCreation(dod.value),
    ...(points === undefined ? {} : { storyPoints: points }),
    ...(teams.value === null || team.value === '' ? {} : { team: team.value }),
    ...(assignee.value.trim() === '' ? {} : { assignee: assignee.value.trim().replace(/^@/, '') }),
  };
  try {
    const body = await send((api) =>
      inSprint.value
        ? api.api.sprints.active.tasks.new.$post({ json })
        : api.api.tasks.$post({ json }),
    );
    emit('created', body.task);
  } catch (failure) {
    const error = ApiError.from(failure);
    if (error.code === 'sprint-add-incomplete') {
      emit('incomplete', error);
      return;
    }
    const field = FIELD_OF[error.code];
    if (field === undefined) formError.value = error;
    else errors.value = { [field]: error.message };
  }
}

const inputClass =
  'min-h-8 rounded-control border border-border-strong bg-surface px-2.5 text-[13px] text-text placeholder:text-text-muted';
const labelClass = 'flex flex-col gap-1 text-[13px] font-medium text-text-secondary';
/** The reason of a refused field: in its tooltip and for screen readers, not on screen. */
const errorClass = 'sr-only';
/** The input class, with a red border when the field is refused. */
const fieldClass = (field: Field) => [
  inputClass,
  errors.value[field] === undefined ? '' : 'border-danger',
];
</script>

<template>
  <AppDialog
    :open="open"
    :title="inSprint ? `New task in ${sprint}` : 'New task'"
    wide
    :dismissible="!loading"
    @close="emit('close')"
  >
    <form
      class="grid grid-cols-3 gap-3 max-[640px]:grid-cols-1"
      novalidate
      data-testid="new-task-form"
      @submit.prevent="submit"
    >
      <p
        v-if="inSprint"
        class="col-span-3 m-0 text-[13px] text-text-secondary max-[640px]:col-span-1"
        data-testid="new-task-sprint-note"
      >
        The task enters {{ sprint }} as Not planned.
      </p>
      <label :class="labelClass">
        Repository
        <select
          v-model="repo"
          :disabled="uploading"
          :class="fieldClass('repo')"
          :aria-invalid="errors.repo !== undefined"
          :title="errors.repo"
          data-testid="new-task-repo"
        >
          <option value="" disabled>Choose a repository</option>
          <option v-for="item in okRepos" :key="repoKey(item.repo)" :value="repoKey(item.repo)">
            {{ item.name ?? repoKey(item.repo) }}
          </option>
        </select>
        <span v-if="errors.repo" role="alert" :class="errorClass" data-testid="new-task-error-repo">
          {{ errors.repo }}
        </span>
      </label>

      <label :class="labelClass">
        Type
        <select
          v-model="type"
          :class="fieldClass('type')"
          :aria-invalid="errors.type !== undefined"
          :title="errors.type"
          :disabled="selectedRepo === undefined"
          data-testid="new-task-type"
        >
          <option value="" disabled>Choose a type</option>
          <option v-for="key in types" :key="key" :value="key">{{ key }}</option>
        </select>
        <span v-if="errors.type" role="alert" :class="errorClass" data-testid="new-task-error-type">
          {{ errors.type }}
        </span>
      </label>

      <label :class="labelClass">
        Priority
        <select
          v-model="priority"
          :class="fieldClass('priority')"
          :aria-invalid="errors.priority !== undefined"
          :title="errors.priority"
          data-testid="new-task-priority"
        >
          <option v-for="choice in PRIORITIES" :key="choice.value" :value="choice.value">
            {{ choice.label }}
          </option>
        </select>
        <span
          v-if="errors.priority"
          role="alert"
          :class="errorClass"
          data-testid="new-task-error-priority"
        >
          {{ errors.priority }}
        </span>
      </label>

      <label :class="labelClass" class="col-span-2 max-[640px]:col-span-1">
        Title
        <input
          v-model="title"
          type="text"
          autofocus
          :class="fieldClass('title')"
          :aria-invalid="errors.title !== undefined"
          :title="errors.title"
          data-testid="new-task-title"
        />
        <span
          v-if="errors.title"
          role="alert"
          :class="errorClass"
          data-testid="new-task-error-title"
        >
          {{ errors.title }}
        </span>
      </label>

      <label :class="labelClass">
        <span data-testid="new-task-points-label"
          >Story points<template v-if="!pointsRequired"> (optional)</template></span
        >
        <input
          v-model="storyPoints"
          type="text"
          inputmode="decimal"
          :class="fieldClass('storyPoints')"
          :aria-invalid="errors.storyPoints !== undefined"
          :title="errors.storyPoints"
          data-testid="new-task-story-points"
        />
        <span
          v-if="errors.storyPoints"
          role="alert"
          :class="errorClass"
          data-testid="new-task-error-story-points"
        >
          {{ errors.storyPoints }}
        </span>
      </label>

      <label v-if="teams !== null" :class="labelClass">
        Team
        <select
          v-model="team"
          :class="fieldClass('team')"
          :aria-invalid="errors.team !== undefined"
          :title="errors.team"
          data-testid="new-task-team"
        >
          <option value="" disabled>Choose a team</option>
          <option v-for="key in teams" :key="key" :value="key">{{ key }}</option>
        </select>
        <span v-if="errors.team" role="alert" :class="errorClass" data-testid="new-task-error-team">
          {{ errors.team }}
        </span>
      </label>

      <!-- Not a <label>: the list of users would end up in the field's name. -->
      <div :class="labelClass">
        <span :id="assigneeLabel">Assignee (optional)</span>
        <LoginCombobox
          v-model="assignee"
          :users="candidates"
          :disabled="selectedRepo === undefined"
          :class="errors.assignee === undefined ? '' : 'border-danger'"
          :aria-invalid="errors.assignee !== undefined"
          :title="errors.assignee"
          :aria-labelledby="assigneeLabel"
          placeholder="Login"
          data-testid="new-task-assignee"
          @focus="loadCandidates"
          @pick="(login) => (assignee = login)"
        />
        <span
          v-if="errors.assignee"
          role="alert"
          :class="errorClass"
          data-testid="new-task-error-assignee"
        >
          {{ errors.assignee }}
        </span>
      </div>

      <div :class="labelClass" class="col-span-3 max-[640px]:col-span-1">
        <span>Description</span>
        <MarkdownEditor
          v-model="description"
          v-model:uploading="uploading"
          label="Description"
          placeholder="Context, links, anything useful. Markdown."
          :repo="selectedRepo?.repo"
          :base-url="previewBaseUrl"
          @uploaded="onUploaded"
        />
        <p
          v-if="uploadsElsewhere.length > 0"
          role="status"
          class="m-0 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] font-normal text-warning-text"
          data-testid="new-task-uploads-elsewhere"
        >
          The files attached above are stored in {{ uploadsElsewhere.join(', ') }}: a task of
          another repository cannot show them. Remove them and attach them again.
        </p>
      </div>

      <div :class="labelClass" class="col-span-3 max-[640px]:col-span-1" data-testid="new-task-dod">
        <span>Definition of Done</span>
        <div
          class="rounded-control border p-1"
          :class="errors.dod === undefined ? 'border-transparent' : 'border-danger'"
          :title="errors.dod"
        >
          <DodEditor v-model="dod" />
        </div>
        <span v-if="errors.dod" role="alert" :class="errorClass" data-testid="new-task-error-dod">
          {{ errors.dod }}
        </span>
      </div>

      <p
        v-if="formError"
        role="alert"
        class="col-span-3 m-0 text-[13px] text-danger-text max-[640px]:col-span-1"
        :data-code="formError.code"
        data-testid="new-task-error"
      >
        {{ formError.message }}
        <template v-if="formError.loginCommand">
          Log in with <code class="font-mono text-xs">{{ formError.loginCommand }}</code>.
        </template>
      </p>

      <div class="col-span-3 flex justify-end gap-2 max-[640px]:col-span-1">
        <AppButton :disabled="loading" data-testid="new-task-cancel" @click="emit('close')">
          Cancel
        </AppButton>
        <AppButton
          type="submit"
          variant="primary"
          icon="plus"
          :disabled="loading || uploading"
          data-testid="new-task-submit"
        >
          Create the task
        </AppButton>
      </div>
    </form>
  </AppDialog>
</template>
