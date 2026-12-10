<script setup lang="ts">
import { RouterLink } from 'vue-router';
import AppButton from '../ui/AppButton.vue';
import AppIcon from '../ui/AppIcon.vue';

defineProps<{ sprintTitle: string; reason?: string | undefined }>();
defineEmits<{ dismiss: [] }>();
</script>

<template>
  <div
    role="alert"
    class="flex items-start gap-2.5 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
    data-testid="planning-refused"
  >
    <AppIcon name="alert" class="mt-0.5" />
    <div class="flex min-w-0 flex-1 flex-col gap-1.5">
      <p class="m-0 font-semibold">
        {{ sprintTitle }} is active: no sprint can be started from this selection.
      </p>
      <p class="m-0">
        One sprint runs at a time. Close {{ sprintTitle }} before planning the next one; tasks can
        still be added to it from their page.
      </p>
      <p v-if="reason !== undefined" class="m-0" data-testid="planning-refused-reason">
        {{ reason }}
      </p>
      <div class="flex flex-wrap items-center gap-3">
        <RouterLink
          to="/kanban"
          class="font-semibold text-warning-text"
          data-testid="planning-refused-kanban"
          >Open {{ sprintTitle }}</RouterLink
        >
        <RouterLink to="/sprints/close" class="text-warning-text">Close the sprint</RouterLink>
        <AppButton size="sm" data-testid="planning-refused-dismiss" @click="$emit('dismiss')">
          Back to the backlog
        </AppButton>
      </div>
    </div>
  </div>
</template>
