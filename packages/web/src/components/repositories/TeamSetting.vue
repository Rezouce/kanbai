<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useApi } from '../../composables/useApi.js';
import { useLatestRequest } from '../../composables/useLatestRequest.js';
import { useTeam } from '../../composables/useTeam.js';
import ErrorBanner from '../ui/ErrorBanner.vue';
import {
  repoHostPath,
  repoKey,
  type FollowedRepository,
  type RepoRef,
  type SprintTeam,
} from './repositories.js';

/**
 * "Your team": the team whose tasks and sprints the screens show in repositories shared by
 * several teams (those whose `.kanbai.yaml` declares `teams`). The choices are the teams the
 * followed repositories declare, and the teams found in the sprints of the repositories that
 * declare none (`Sprint 4 · api`, `GET /api/team/sprint-teams`, read again when the followed
 * repositories change); a change is saved at once. Repositories whose sprints cannot be read,
 * or a failed read, are said under the select. Shown only when there is a team to choose, such a
 * warning, or the user already has a team.
 */
const props = defineProps<{ repos: readonly FollowedRepository[] }>();

const { send, loading, error } = useApi();
const { team, setTeam } = useTeam();
/** Its failure only leaves these choices out, and is said: the declared teams can still be chosen. */
const sprintTeamsApi = useApi();
const sprintTeams = ref<readonly SprintTeam[]>([]);
/** Repositories whose sprints could not be read: a team of theirs may be missing. */
const sprintWarnings = ref<readonly string[]>([]);
/** The latest read wins: the followed repositories may change while one is on its way. */
const sprintTeamsReads = useLatestRequest();
watch(
  () => props.repos,
  async () => {
    const isLatest = sprintTeamsReads.begin();
    const body = await sprintTeamsApi.call((api) => api.api.team['sprint-teams'].$get());
    if (body === undefined || !isLatest()) return;
    sprintTeams.value = body.teams;
    sprintWarnings.value = body.warnings.map((warning) => warning.message);
  },
  { immediate: true },
);
const selectId = useId();

/** A repository as the screen names it: the display name of its followed entry, else `host/path`. */
function repoLabel(repo: RepoRef): string {
  const followed = props.repos.find((item) => repoKey(item.repo) === repoKey(repo));
  return followed?.name ?? repoHostPath(repo);
}

/** Teams declared by the followed repositories, with the repositories that declare each. */
const declared = computed(() => {
  const byTeam = new Map<string, string[]>();
  for (const item of props.repos) {
    if (item.rules.status !== 'ok') continue;
    for (const key of item.rules.rules.teams ?? []) {
      byTeam.set(key, [...(byTeam.get(key) ?? []), repoLabel(item.repo)]);
    }
  }
  return byTeam;
});
const shared = computed(() =>
  props.repos.filter((item) => item.rules.status === 'ok' && item.rules.rules.teams !== undefined),
);
/** Teams found in the sprints of repositories without `teams`, with those repositories. */
const fromSprints = computed(
  () => new Map(sprintTeams.value.map(({ team: key, repos }) => [key, repos.map(repoLabel)])),
);
const choices = computed(() => {
  const keys = [...new Set([...declared.value.keys(), ...fromSprints.value.keys()])].sort();
  const current = team.value;
  return current == null || keys.includes(current) ? keys : [...keys, current].sort();
});
const sprintProblems = computed(() =>
  sprintTeamsApi.error.value === null
    ? sprintWarnings.value
    : [`The teams of the sprints cannot be read: ${sprintTeamsApi.error.value.message}`],
);
const visible = computed(
  () =>
    declared.value.size > 0 ||
    fromSprints.value.size > 0 ||
    sprintProblems.value.length > 0 ||
    (team.value ?? null) !== null,
);

/** `api (Billing, acme/web)`: where the sprints of each team found that way run, sorted by the server. */
const sprintTeamsText = computed(() =>
  [...fromSprints.value].map(([key, names]) => `${key} (${names.join(', ')})`).join(', '),
);

const selected = ref('');
watch(team, (value) => (selected.value = value ?? ''), { immediate: true });
const saved = ref(false);

/** Repositories with teams that do not declare the selected team: all their teams' tasks hide. */
const missingIn = computed(() =>
  selected.value === ''
    ? []
    : shared.value
        .filter(
          (item) =>
            item.rules.status === 'ok' && !(item.rules.rules.teams ?? []).includes(selected.value),
        )
        .map((item) => repoLabel(item.repo)),
);

async function save(): Promise<void> {
  saved.value = false;
  const value = selected.value === '' ? null : selected.value;
  try {
    const body = await send((api) => api.api.team.$put({ json: { team: value } }));
    setTeam(body.team);
    saved.value = true;
  } catch {
    selected.value = team.value ?? '';
  }
}
</script>

<template>
  <section
    v-if="visible"
    class="flex flex-col gap-3 rounded-card border border-border bg-surface px-5 py-4"
    aria-labelledby="team-title"
    data-testid="team-setting"
  >
    <h2 id="team-title" class="m-0 text-[15px] font-semibold">Your team</h2>
    <div class="flex flex-wrap items-end gap-3">
      <div class="flex min-w-48 flex-col gap-1">
        <label :for="selectId" class="text-xs font-medium text-text-secondary">Team</label>
        <select
          :id="selectId"
          v-model="selected"
          :disabled="loading || team === undefined"
          class="min-h-8 rounded-control border border-border-strong bg-surface px-2 text-[13px] text-text focus:border-accent focus:outline-none"
          data-testid="team-select"
          @change="save"
        >
          <option value="">No team: show every task</option>
          <option v-for="key in choices" :key="key" :value="key">{{ key }}</option>
        </select>
      </div>
      <p
        v-if="saved && !loading"
        role="status"
        class="m-0 pb-1.5 text-[13px] text-success-text"
        data-testid="team-saved"
      >
        Saved.
      </p>
    </div>
    <p class="m-0 text-xs text-text-muted">
      In a repository shared by several teams, the backlog, the Kanban and the sprints show the
      tasks of your team, and the tasks you create get its label. Tasks without team stay visible to
      everyone. In every repository, your sprints carry the name of your team (Sprint 4 · api).
    </p>
    <p
      v-if="fromSprints.size > 0"
      class="m-0 text-xs text-text-muted"
      data-testid="team-from-sprints"
    >
      Found in the sprints of repositories that declare no teams: {{ sprintTeamsText }}.
    </p>
    <div v-if="sprintProblems.length > 0" class="text-xs text-warning-text">
      <p class="m-0" data-testid="team-sprint-warnings-hint">
        A team of these sprints may be missing from the list. Refresh to read them again.
      </p>
      <ul class="m-0 list-none p-0" data-testid="team-sprint-warnings">
        <li v-for="(problem, index) in sprintProblems" :key="index">{{ problem }}</li>
      </ul>
    </div>
    <p
      v-if="missingIn.length > 0"
      class="m-0 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
      data-testid="team-missing"
    >
      {{ missingIn.join(', ') }} {{ missingIn.length === 1 ? 'does' : 'do' }} not declare
      {{ selected }}: the tasks of {{ missingIn.length === 1 ? 'its' : 'their' }} teams are hidden.
    </p>
    <ErrorBanner v-if="error" :error="error" title="Your team cannot be saved." />
  </section>
</template>
