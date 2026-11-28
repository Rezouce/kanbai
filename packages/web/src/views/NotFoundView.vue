<script setup lang="ts">
import { RouterLink } from 'vue-router';
import EmptyState from '../components/ui/EmptyState.vue';
</script>

<template>
  <EmptyState title="Page not found" icon="alert" data-testid="not-found-view">
    <template #description>Nothing lives at this address.</template>
    <RouterLink to="/backlog" class="text-[13px] font-medium text-accent hover:underline">
      Go to the backlog
    </RouterLink>
  </EmptyState>
</template>
