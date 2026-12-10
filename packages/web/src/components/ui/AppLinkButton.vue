<script setup lang="ts">
import { RouterLink, type RouteLocationRaw } from 'vue-router';
import AppIcon from './AppIcon.vue';
import type { IconName } from './icons.js';

/** A link that looks like the outlined `AppButton`: an action that opens another screen. */
defineProps<{ to: RouteLocationRaw; icon?: IconName | undefined }>();
</script>

<template>
  <RouterLink
    :to="to"
    class="inline-flex min-h-8 items-center gap-1.5 rounded-control border border-border-strong bg-surface px-3 text-[13px] font-medium text-text no-underline hover:bg-surface-hover"
  >
    <AppIcon v-if="icon" :name="icon" />
    <slot />
  </RouterLink>
</template>
