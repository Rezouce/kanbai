<script setup lang="ts">
import { computed } from 'vue';
import type { ApiError } from '../../api.js';
import AppIcon from './AppIcon.vue';

/**
 * Shows a failed API call. For a forge authentication error (401), it adds how to log in again:
 * the exact `gh` / `glab` command when the server gives it.
 */
const props = defineProps<{ error: ApiError; title?: string }>();

const isAuthError = computed(() => props.error.status === 401 || props.error.code === 'forge-auth');
</script>

<template>
  <div
    role="alert"
    class="flex items-start gap-2.5 rounded-control border border-danger-border bg-danger-soft px-3 py-2 text-[13px] text-danger-text"
    :data-code="error.code"
  >
    <AppIcon name="alert" class="mt-0.5" />
    <div class="flex min-w-0 flex-1 flex-col gap-1">
      <p class="m-0">
        <template v-if="title"
          ><strong class="font-semibold">{{ title }}</strong
          >{{ ' ' }}</template
        >{{ error.message }}
      </p>
      <p v-if="isAuthError" class="m-0" data-testid="error-login-hint">
        <template v-if="error.loginCommand">
          Log in to the forge in a terminal, then press Refresh:
          <code
            class="rounded-sm bg-surface px-1.5 py-0.5 font-mono text-xs text-text select-all"
            >{{ error.loginCommand }}</code
          >
        </template>
        <template v-else>
          Log in to the forge with <code class="font-mono text-xs">gh auth login</code> or
          <code class="font-mono text-xs">glab auth login</code>, then press Refresh.
        </template>
      </p>
    </div>
    <slot />
  </div>
</template>
