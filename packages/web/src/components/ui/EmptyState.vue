<script setup lang="ts">
import AppIcon from './AppIcon.vue';
import type { IconName } from './icons.js';

/** Placeholder of a list or screen with nothing to show; the slot holds its actions. */
defineProps<{ title: string; icon?: IconName }>();
</script>

<template>
  <section
    class="flex flex-col items-center gap-2 rounded-card border border-dashed border-border-strong bg-surface px-6 py-10 text-center"
  >
    <span
      v-if="icon"
      class="mb-1 inline-flex size-10 items-center justify-center rounded-full bg-accent-soft text-accent-text"
    >
      <AppIcon :name="icon" :size="20" />
    </span>
    <h2 class="m-0 text-base font-semibold">{{ title }}</h2>
    <div class="max-w-md text-[13px] text-text-secondary">
      <slot name="description" />
    </div>
    <div v-if="$slots.default" class="mt-2 flex flex-wrap justify-center gap-2">
      <slot />
    </div>
  </section>
</template>
