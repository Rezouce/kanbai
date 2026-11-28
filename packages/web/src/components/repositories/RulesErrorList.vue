<script setup lang="ts">
import { computed } from 'vue';
import { splitRulesErrors } from './repositories.js';

/** The errors of an invalid `.kanbai.yaml`, each with the YAML path of the faulty value. */
const props = defineProps<{ errors: readonly string[] }>();
const items = computed(() => splitRulesErrors(props.errors));
</script>

<template>
  <ul class="m-0 flex list-none flex-col gap-1 p-0 text-[13px]" data-testid="rules-errors">
    <li v-for="(item, index) in items" :key="index" class="flex flex-wrap items-baseline gap-1.5">
      <code
        v-if="item.path"
        class="rounded-sm bg-surface-hover px-1.5 py-0.5 font-mono text-xs text-text"
        data-testid="rules-error-path"
        >{{ item.path }}</code
      >
      <span class="text-text-secondary" data-testid="rules-error-message">{{ item.message }}</span>
    </li>
  </ul>
</template>
