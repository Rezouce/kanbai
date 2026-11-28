<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import EmptyState from '../components/ui/EmptyState.vue';

/** Stands for a screen that a later issue builds. */
const route = useRoute();
const params = computed(() =>
  Object.entries(route.params).map(([name, value]) => ({
    name,
    value: Array.isArray(value) ? value.join('/') : value,
  })),
);
</script>

<template>
  <EmptyState :title="route.meta.title" icon="layout" data-testid="placeholder-view">
    <template #description>
      <p class="m-0">This screen is not built yet.</p>
      <p v-for="param in params" :key="param.name" class="m-0 mt-1">
        {{ param.name }}: <code class="font-mono text-xs">{{ param.value }}</code>
      </p>
    </template>
  </EmptyState>
</template>
