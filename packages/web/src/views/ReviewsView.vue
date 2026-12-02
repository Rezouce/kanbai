<script setup lang="ts">
import { computed, onMounted, ref, shallowRef, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { ApiError } from '../api.js';
import { repoKey, repoNames } from '../components/backlog/backlog.js';
import type { FollowedRepository } from '../components/repositories/repositories.js';
import {
  approvalsLabel,
  hideApprovedFromQuery,
  hideApprovedToQuery,
  requestNumber,
  timeAgo,
  type PendingReview,
  type ReviewWarning,
} from '../components/reviews/reviews.js';
import AppButton from '../components/ui/AppButton.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppPill from '../components/ui/AppPill.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import ErrorBanner from '../components/ui/ErrorBanner.vue';
import { useApi } from '../composables/useApi.js';

/**
 * `/reviews`: the open pull/merge requests of every followed repository that wait for the
 * user's approval (not drafts, not theirs, not approved by them), oldest first. Each one opens on
 * the forge. A toggle, kept in the URL query, hides those the forge says have enough approvals.
 */
const route = useRoute();
const router = useRouter();
const reviews = useApi();
const reposApi = useApi();

const items = ref<readonly PendingReview[] | null>(null);
const warnings = ref<readonly ReviewWarning[]>([]);
const repos = ref<readonly FollowedRepository[]>([]);
const loadError = shallowRef<ApiError | null>(null);

const hideApproved = computed<boolean>({
  get: () => hideApprovedFromQuery(route.query),
  set: (hide) => void router.replace({ query: hideApprovedToQuery(hide) }),
});
const names = computed(() => repoNames(repos.value));

let latest = 0;

async function loadReviews(): Promise<void> {
  const request = ++latest;
  let body;
  try {
    body = await reviews.send((api) =>
      api.api.reviews.$get({ query: hideApprovedToQuery(hideApproved.value) }),
    );
  } catch (error) {
    if (request === latest) loadError.value = ApiError.from(error);
    return;
  }
  // A newer request (the toggle changed meanwhile) wins.
  if (request !== latest) return;
  loadError.value = null;
  items.value = body.items;
  warnings.value = body.warnings;
}

async function loadRepos(): Promise<void> {
  const body = await reposApi.call((api) => api.api.repos.$get());
  if (body !== undefined) repos.value = body.repos;
}

watch(
  () => route.query,
  () => void loadReviews(),
);

onMounted(() => {
  void loadRepos();
  void loadReviews();
});
</script>

<template>
  <div class="flex flex-col gap-4" data-testid="view-reviews">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
      <p class="m-0 text-[13px] text-text-secondary">
        Open pull and merge requests waiting for your approval: not drafts, not yours.
      </p>
      <label class="inline-flex cursor-pointer sm:ml-auto items-center gap-2 text-[13px] text-text">
        <input
          v-model="hideApproved"
          type="checkbox"
          class="size-4 accent-accent"
          data-testid="reviews-hide-approved"
        />
        Hide those with enough approvals
      </label>
      <span v-if="items !== null" class="text-xs text-text-muted" data-testid="reviews-count">
        {{ items.length }} request{{ items.length === 1 ? '' : 's' }}
      </span>
      <AppButton
        variant="ghost"
        size="sm"
        icon="refresh"
        aria-label="Read the requests again from the forge"
        title="Read the requests again from the forge"
        :disabled="reviews.loading.value"
        :class="reviews.loading.value ? 'animate-pulse' : ''"
        data-testid="reviews-refresh"
        @click="loadReviews"
      />
    </div>

    <div
      v-if="warnings.length > 0"
      role="alert"
      class="flex items-start gap-2.5 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
      data-testid="repo-warnings"
    >
      <AppIcon name="alert" class="mt-0.5" />
      <div class="flex min-w-0 flex-1 flex-col gap-1">
        <p class="m-0 font-semibold">
          {{
            warnings.length === 1
              ? 'One repository cannot be read: its requests are missing.'
              : `${warnings.length} repositories cannot be read: their requests are missing.`
          }}
        </p>
        <ul class="m-0 list-none p-0">
          <li
            v-for="warning in warnings"
            :key="`${repoKey(warning.repo)} ${warning.code}`"
            data-testid="repo-warning"
            :data-code="warning.code"
          >
            {{ warning.message }}
          </li>
        </ul>
      </div>
    </div>
    <ErrorBanner v-if="loadError" :error="loadError" title="The requests cannot be read." />

    <p v-if="items === null && reviews.loading.value" class="m-0 text-[13px] text-text-muted">
      Loading…
    </p>
    <template v-else-if="items !== null && items.length === 0">
      <EmptyState
        v-if="repos.length === 0"
        title="No repository followed"
        icon="projects"
        data-testid="reviews-empty"
      >
        <template #description>
          <p class="m-0">Reviews lists the open requests of the repositories KanbAI follows.</p>
        </template>
        <RouterLink to="/repositories" class="text-[13px] font-semibold text-accent-text"
          >Follow a repository</RouterLink
        >
      </EmptyState>
      <EmptyState v-else title="Nothing to review" icon="review" data-testid="reviews-empty">
        <template #description>
          <p class="m-0">
            {{
              hideApproved
                ? 'Every open request is approved by you or has enough approvals.'
                : 'You approved every open request of the followed repositories.'
            }}
          </p>
        </template>
        <AppButton
          v-if="hideApproved"
          data-testid="reviews-empty-show-all"
          @click="hideApproved = false"
          >Show those with enough approvals</AppButton
        >
      </EmptyState>
    </template>
    <ul
      v-else-if="items !== null"
      class="m-0 flex list-none flex-col gap-2 p-0"
      data-testid="reviews-list"
    >
      <li v-for="item in items" :key="item.ref" data-testid="review-row" :data-ref="item.ref">
        <a
          :href="item.url"
          target="_blank"
          rel="noopener noreferrer"
          class="relative flex flex-wrap items-center gap-x-3 gap-y-1.5 overflow-hidden rounded-card border border-border bg-surface py-2.5 pr-3 pl-4 text-text no-underline transition-colors hover:border-border-strong"
          :aria-label="`${item.ref}: ${item.title}, by ${item.author}, ${approvalsLabel(item).text}. Opens on the forge.`"
          data-testid="review-link"
        >
          <span
            class="absolute inset-y-0 left-0 w-1"
            :class="item.approved ? 'bg-success' : 'bg-warning'"
            aria-hidden="true"
          />
          <span class="flex min-w-0 flex-1 basis-64 flex-col gap-0.5">
            <span class="truncate text-sm font-medium" data-testid="review-title">{{
              item.title
            }}</span>
            <span class="text-[11px] text-text-muted">
              <span data-testid="review-repo">{{
                names.get(repoKey(item.repo)) ?? repoKey(item.repo)
              }}</span>
              <span class="ml-1" data-testid="review-number">{{ requestNumber(item) }}</span>
              · by <span data-testid="review-author">@{{ item.author }}</span> · opened
              <time :datetime="item.createdAt" :title="new Date(item.createdAt).toLocaleString()">{{
                timeAgo(item.createdAt)
              }}</time>
            </span>
          </span>
          <span class="flex items-center gap-2">
            <AppPill
              :tone="item.approved ? 'success' : 'neutral'"
              :title="approvalsLabel(item).title"
              data-testid="review-approvals"
              :data-approved="item.approved"
              >{{ approvalsLabel(item).text }}</AppPill
            >
            <AppIcon name="external" class="text-text-muted" />
          </span>
        </a>
      </li>
    </ul>
  </div>
</template>
