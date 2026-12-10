<script setup lang="ts">
import { ICON_PATHS, type IconName } from './icons.js';

/** Decorative stroke icon; always hidden from assistive technologies. */
defineProps<{ name: IconName; size?: number }>();
</script>

<template>
  <svg
    class="flex-none"
    :width="size ?? 16"
    :height="size ?? 16"
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    stroke-width="1.8"
    stroke-linecap="round"
    stroke-linejoin="round"
    aria-hidden="true"
    focusable="false"
    :data-icon="name"
  >
    <path v-for="d in ICON_PATHS[name]" :key="d" :d="d" />
  </svg>
</template>
