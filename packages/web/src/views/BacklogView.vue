<script setup lang="ts">
import { computed, onMounted, ref, shallowRef, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { ApiError } from '../api.js';
import BacklogFilterBar, { type FilterGroup } from '../components/backlog/BacklogFilterBar.vue';
import BacklogRow from '../components/backlog/BacklogRow.vue';
import NewTaskDialog from '../components/backlog/NewTaskDialog.vue';
import {
  BACKLOG_STATUSES,
  PRIORITIES,
  filtersFromQuery,
  filtersToQuery,
  hasFilters,
  repoKey,
  taskRoute,
  type BacklogFilters,
  type BacklogItem,
  type BacklogWarning,
} from '../components/backlog/backlog.js';
import type { FollowedRepository } from '../components/repositories/repositories.js';
import AppButton from '../components/ui/AppButton.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import ErrorBanner from '../components/ui/ErrorBanner.vue';
import { useApi } from '../composables/useApi.js';

/**
 * `/backlog`: the open tasks of every followed repository, filtered (filters kept in the URL
 * query), with task creation and a per-row actions menu.
 */
const route = useRoute();
const router = useRouter();
const backlog = useApi();
const reposApi = useApi();

const items = ref<readonly BacklogItem[] | null>(null);
const warnings = ref<readonly BacklogWarning[]>([]);
const repos = ref<readonly FollowedRepository[]>([]);
/** Assignees seen in the backlog, so that filtering on one keeps the others as choices. */
const knownAssignees = ref(new Map<string, string>());
const notice = ref<{ text: string; link?: string } | null>(null);
const actionError = shallowRef<ApiError | null>(null);
/** Why the latest backlog read failed. A stale request never sets it. */
const loadError = shallowRef<ApiError | null>(null);
const creating = ref(false);

const filters = computed<BacklogFilters>({
  get: () => filtersFromQuery(route.query),
  set: (next) => void router.replace({ query: filtersToQuery(next) }),
});

/** Repository errors send the user to `/repositories`; other warnings are about tasks. */
const REPO_ERRORS = new Set(['repo-not-found', 'missing-rules', 'invalid-rules', 'unreachable']);
const repoErrors = computed(() => warnings.value.filter((w) => REPO_ERRORS.has(w.code)));
const otherWarnings = computed(() => warnings.value.filter((w) => !REPO_ERRORS.has(w.code)));

const okRepos = computed(() => repos.value.filter((item) => item.rules.status === 'ok'));
const typesByRepo = computed(
  () =>
    new Map(
      okRepos.value.map((item) => [
        repoKey(item.repo),
        item.rules.status === 'ok' ? Object.keys(item.rules.rules.types) : [],
      ]),
    ),
);

const groups = computed<FilterGroup[]>(() => {
  const types = [...new Set([...typesByRepo.value.values()].flat())].sort();
  const assignees = [...knownAssignees.value.entries()].sort(([a], [b]) => a.localeCompare(b));
  return [
    {
      key: 'repo',
      title: 'Repository',
      choices: repos.value.map((item) => ({
        value: repoKey(item.repo),
        label: repoKey(item.repo),
      })),
    },
    {
      key: 'type',
      title: 'Type',
      choices: [
        ...types.map((type) => ({ value: type, label: type })),
        { value: '', label: 'No type' },
      ],
    },
    { key: 'priority', title: 'Priority', choices: PRIORITIES },
    { key: 'status', title: 'Status', choices: BACKLOG_STATUSES },
    {
      key: 'assignee',
      title: 'Assignee',
      choices: [
        { value: '', label: 'Unassigned' },
        ...assignees.map(([login, label]) => ({ value: login, label })),
      ],
    },
    {
      key: 'ready',
      title: 'Ready',
      choices: [
        { value: 'true', label: 'Ready' },
        { value: 'false', label: 'Not ready' },
      ],
    },
    {
      key: 'blocked',
      title: 'Blocked',
      choices: [
        { value: 'true', label: 'Blocked' },
        { value: 'false', label: 'Not blocked' },
      ],
    },
    {
      key: 'anomalies',
      title: 'Needs attention',
      choices: [{ value: 'true', label: 'Needs attention only' }],
    },
  ];
});

let latest = 0;

async function loadBacklog(): Promise<void> {
  const request = ++latest;
  const query = filtersToQuery(filters.value) as Record<string, string[]>;
  let body;
  try {
    body = await backlog.send((api) => api.api.backlog.$get({ query }));
  } catch (error) {
    if (request === latest) loadError.value = ApiError.from(error);
    return;
  }
  // A newer request (filters changed meanwhile) wins.
  if (request !== latest) return;
  loadError.value = null;
  items.value = body.items;
  warnings.value = body.warnings;
  const assignees = new Map(knownAssignees.value);
  for (const item of body.items) {
    if (item.assignee !== null) {
      const { login, name } = item.assignee;
      assignees.set(login, name === null ? login : `${name} (${login})`);
    }
  }
  knownAssignees.value = assignees;
}

async function loadRepos(): Promise<void> {
  const body = await reposApi.call((api) => api.api.repos.$get());
  if (body !== undefined) repos.value = body.repos;
}

watch(
  () => route.query,
  () => void loadBacklog(),
);

onMounted(() => {
  void loadRepos();
  void loadBacklog();
});

function onUpdated(message: string): void {
  actionError.value = null;
  notice.value = { text: message };
  void loadBacklog();
}

function onFailed(error: ApiError): void {
  notice.value = null;
  actionError.value = error;
}

function onCreated(ref: string): void {
  creating.value = false;
  actionError.value = null;
  notice.value = { text: `Created ${ref}.`, link: taskRoute(ref) };
  void loadBacklog();
}

function clearFilters(): void {
  filters.value = filtersFromQuery({});
}
</script>

<template>
  <div class="flex flex-col gap-4" data-testid="view-backlog">
    <div class="flex flex-wrap items-center gap-2">
      <AppButton
        variant="primary"
        icon="plus"
        :disabled="okRepos.length === 0"
        data-testid="new-task-open"
        @click="creating = true"
      >
        New task
      </AppButton>
      <span class="flex-1" />
      <span v-if="items !== null" class="text-xs text-text-muted" data-testid="backlog-count">
        {{ items.length }} task{{ items.length === 1 ? '' : 's' }}
      </span>
    </div>

    <BacklogFilterBar v-model="filters" :groups="groups" />

    <div
      v-if="repoErrors.length > 0"
      role="alert"
      class="flex items-start gap-2.5 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
      data-testid="repo-warnings"
    >
      <AppIcon name="alert" class="mt-0.5" />
      <div class="flex min-w-0 flex-1 flex-col gap-1">
        <p class="m-0 font-semibold">
          {{
            repoErrors.length === 1
              ? 'One repository cannot be read: its tasks are missing.'
              : `${repoErrors.length} repositories cannot be read: their tasks are missing.`
          }}
        </p>
        <ul class="m-0 list-none p-0">
          <li
            v-for="warning in repoErrors"
            :key="`${repoKey(warning.repo)} ${warning.code}`"
            data-testid="repo-warning"
            :data-code="warning.code"
          >
            {{ warning.message }}
          </li>
        </ul>
        <RouterLink
          to="/repositories"
          class="font-semibold text-warning-text"
          data-testid="repo-warnings-link"
          >Open Repositories</RouterLink
        >
      </div>
    </div>
    <ul
      v-if="otherWarnings.length > 0"
      role="status"
      class="m-0 flex list-none flex-col gap-1 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
    >
      <li
        v-for="(warning, index) in otherWarnings"
        :key="index"
        data-testid="task-warning"
        :data-code="warning.code"
      >
        {{ warning.message }}
      </li>
    </ul>

    <p
      v-if="notice"
      role="status"
      class="m-0 rounded-control border border-border bg-success-soft px-3 py-2 text-[13px] text-success-text"
      data-testid="backlog-notice"
    >
      {{ notice.text }}
      <RouterLink v-if="notice.link" :to="notice.link" class="font-semibold text-success-text"
        >Open it</RouterLink
      >
    </p>
    <ErrorBanner v-if="actionError" :error="actionError" title="The change was refused." />
    <ErrorBanner v-if="loadError" :error="loadError" title="The backlog cannot be read." />

    <p v-if="items === null && backlog.loading.value" class="m-0 text-[13px] text-text-muted">
      Loading…
    </p>
    <template v-else-if="items !== null && items.length === 0">
      <EmptyState
        v-if="hasFilters(filters)"
        title="No task matches the filters"
        icon="backlog"
        data-testid="backlog-empty"
      >
        <template #description>
          <p class="m-0">Change or clear the filters to see more tasks.</p>
        </template>
        <AppButton data-testid="backlog-empty-clear" @click="clearFilters">Clear filters</AppButton>
      </EmptyState>
      <EmptyState
        v-else-if="repos.length === 0"
        title="No repository followed"
        icon="projects"
        data-testid="backlog-empty"
      >
        <template #description>
          <p class="m-0">The backlog lists the open issues of the repositories KanbAI follows.</p>
        </template>
        <RouterLink to="/repositories" class="text-[13px] font-semibold text-accent-text"
          >Follow a repository</RouterLink
        >
      </EmptyState>
      <EmptyState v-else title="The backlog is empty" icon="backlog" data-testid="backlog-empty">
        <template #description>
          <p class="m-0">No open issue in the followed repositories.</p>
        </template>
      </EmptyState>
    </template>
    <ul
      v-else-if="items !== null"
      class="m-0 flex list-none flex-col gap-2 p-0"
      data-testid="backlog-list"
    >
      <BacklogRow
        v-for="item in items"
        :key="item.ref"
        :item="item"
        :types="typesByRepo.get(repoKey(item.repo)) ?? []"
        @updated="onUpdated"
        @failed="onFailed"
      />
    </ul>

    <NewTaskDialog
      :open="creating"
      :repos="okRepos"
      @close="creating = false"
      @created="onCreated"
    />
  </div>
</template>
