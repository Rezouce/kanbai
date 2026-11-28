<script setup lang="ts">
import type { ApiError } from '../../api.js';
import AppIcon from './AppIcon.vue';

/**
 * Shows a failed API call. For a forge authentication error (401) that logging in fixes, it adds
 * the exact `gh` / `glab` login command given by the server. Other 401s (CLI missing, timed out)
 * only show the server's message, which says what to do instead.
 */
defineProps<{ error: ApiError; title?: string }>();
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
      <p v-if="error.loginCommand" class="m-0" data-testid="error-login-hint">
        Log in to the forge in a terminal, then press Refresh:
        <code class="rounded-sm bg-surface px-1.5 py-0.5 font-mono text-xs text-text select-all">{{
          error.loginCommand
        }}</code>
      </p>
    </div>
    <slot />
  </div>
</template>
