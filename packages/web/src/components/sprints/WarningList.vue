<script setup lang="ts">
import AppIcon from '../ui/AppIcon.vue';

/** Warnings KanbAI shows without refusing to show the data: a title and one line per warning. */
defineProps<{
  title: string;
  warnings: readonly { readonly code: string; readonly message: string }[];
}>();
</script>

<template>
  <div
    v-if="warnings.length > 0"
    role="status"
    class="flex items-start gap-2.5 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
  >
    <AppIcon name="alert" class="mt-0.5" />
    <div class="flex min-w-0 flex-1 flex-col gap-1">
      <p class="m-0 font-semibold">{{ title }}</p>
      <ul class="m-0 list-none p-0">
        <li
          v-for="(warning, index) in warnings"
          :key="index"
          data-testid="warning"
          :data-code="warning.code"
        >
          {{ warning.message }}
        </li>
      </ul>
    </div>
  </div>
</template>
