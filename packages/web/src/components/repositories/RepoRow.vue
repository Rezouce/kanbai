<script setup lang="ts">
import { computed, ref } from 'vue';
import { useApi } from '../../composables/useApi.js';
import AppButton from '../ui/AppButton.vue';
import AppIcon from '../ui/AppIcon.vue';
import AppPill, { type PillTone } from '../ui/AppPill.vue';
import ConfirmDialog from '../ui/ConfirmDialog.vue';
import MissingRulesDialog from './MissingRulesDialog.vue';
import RulesErrorList from './RulesErrorList.vue';
import { FORGE_NAMES, repoName, repoUrl, type FollowedRepository } from './repositories.js';

/** One followed repository: forge, link, state of its rules, and Unfollow. */
const props = defineProps<{ item: FollowedRepository }>();
const emit = defineEmits<{ unfollowed: [] }>();

const { send } = useApi();
const rulesDialogOpen = ref(false);

const UNFOLLOW_CONSEQUENCES = [
  'KanbAI stops showing its tasks in the backlog, the Kanban and the sprints.',
  'Nothing changes on the forge: issues, labels, milestones and comments stay.',
];

const STATUSES: Record<FollowedRepository['rules']['status'], { label: string; tone: PillTone }> = {
  ok: { label: 'Rules OK', tone: 'success' },
  'missing-rules': { label: 'No .kanbai.yaml', tone: 'warning' },
  'invalid-rules': { label: 'Invalid .kanbai.yaml', tone: 'danger' },
  unreachable: { label: 'Unreachable', tone: 'danger' },
};

const name = computed(() => repoName(props.item.repo));
const status = computed(() => STATUSES[props.item.rules.status]);
const types = computed(() =>
  props.item.rules.status === 'ok' ? Object.keys(props.item.rules.rules.types) : [],
);

async function unfollow(): Promise<void> {
  const { host, path } = props.item.repo;
  await send((api) => api.api.repos[':host'][':path{.+}'].$delete({ param: { host, path } }));
}
</script>

<template>
  <li
    class="flex flex-col gap-2 border-b border-border px-5 py-3.5 last:border-b-0"
    data-testid="repo-row"
    :data-repo="name"
    :data-status="item.rules.status"
  >
    <div class="flex flex-wrap items-center gap-3">
      <span
        class="inline-flex size-7 items-center justify-center rounded-control bg-surface-hover text-text-secondary"
        :title="FORGE_NAMES[item.repo.forge]"
        data-testid="repo-forge"
        :data-forge="item.repo.forge"
      >
        <AppIcon :name="item.repo.forge" />
        <span class="sr-only">{{ FORGE_NAMES[item.repo.forge] }}</span>
      </span>
      <a
        :href="repoUrl(item.repo)"
        target="_blank"
        rel="noopener noreferrer"
        class="inline-flex min-w-0 items-center gap-1 text-[14px] font-medium break-all text-accent-text no-underline hover:underline"
        data-testid="repo-link"
      >
        {{ name }}
        <AppIcon name="external" :size="13" class="text-text-muted" />
      </a>
      <AppPill :tone="status.tone" data-testid="repo-status">{{ status.label }}</AppPill>
      <div class="ml-auto">
        <ConfirmDialog
          trigger-label="Unfollow"
          trigger-variant="danger"
          :title="`Unfollow ${name}?`"
          :consequences="UNFOLLOW_CONSEQUENCES"
          confirm-label="Unfollow"
          :action="unfollow"
          @done="emit('unfollowed')"
        />
      </div>
    </div>

    <p
      v-if="item.rules.status === 'ok'"
      class="m-0 text-xs text-text-muted"
      data-testid="repo-types"
    >
      Types: {{ types.join(', ') }}
    </p>
    <div
      v-else-if="item.rules.status === 'missing-rules'"
      class="flex flex-wrap items-center gap-2 text-[13px] text-text-secondary"
    >
      <span>
        KanbAI cannot read its tasks until
        <code class="font-mono text-xs text-text">{{ item.rules.file }}</code> is committed on
        <code class="font-mono text-xs text-text">{{ item.rules.defaultBranch }}</code>.
      </span>
      <AppButton size="sm" data-testid="show-rules-dialog" @click="rulesDialogOpen = true">
        How to fix
      </AppButton>
      <MissingRulesDialog
        :open="rulesDialogOpen"
        :repo="item.repo"
        :file="item.rules.file"
        :default-branch="item.rules.defaultBranch"
        :default-rules="item.rules.defaultRules"
        next-step="press Refresh"
        @close="rulesDialogOpen = false"
      />
    </div>
    <div v-else-if="item.rules.status === 'invalid-rules'" class="flex flex-col gap-1.5">
      <p class="m-0 text-[13px] text-text-secondary">
        Fix these errors on the default branch, then press Refresh:
      </p>
      <RulesErrorList :errors="item.rules.errors" />
    </div>
    <p v-else class="m-0 text-[13px] text-danger-text" data-testid="repo-unreachable">
      {{ item.rules.message }}
    </p>
  </li>
</template>
