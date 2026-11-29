<script setup lang="ts">
import type { SaveState } from '../../composables/useOptimisticField.js';
import AppIcon from './AppIcon.vue';

/**
 * Where a field write stands: a spinner while saving, a check once saved, a cross when it failed.
 * Nothing when idle. Screen readers hear the state.
 */
defineProps<{ state: SaveState; size?: number }>();

const LABELS: Record<SaveState, string> = {
  idle: '',
  saving: 'Saving',
  saved: 'Saved',
  failed: 'Not saved',
};
</script>

<template>
  <span
    class="inline-flex shrink-0 items-center justify-center"
    role="status"
    :data-state="state"
    data-testid="save-status"
  >
    <span
      v-if="state === 'saving'"
      class="inline-block animate-spin rounded-full border-2 border-border-strong border-t-accent"
      :style="{ width: `${size ?? 12}px`, height: `${size ?? 12}px` }"
    />
    <AppIcon v-else-if="state === 'saved'" name="check" :size="size ?? 12" class="text-success" />
    <AppIcon v-else-if="state === 'failed'" name="close" :size="size ?? 12" class="text-danger" />
    <span class="sr-only">{{ LABELS[state] }}</span>
  </span>
</template>
