<script setup lang="ts">
import type { ApiError } from '../../api.js';
import { useApi } from '../../composables/useApi.js';
import { useConfirmDiscard } from '../../composables/useUnsavedChanges.js';
import AppButton from '../ui/AppButton.vue';

/**
 * Clears the server's cache of forge reads (`POST /api/refresh`). On success, `refreshed` tells
 * the shell to read the current screen again; on failure, `failed` carries the error. While the
 * screen holds unsaved input, which mounting it again would lose, it asks first.
 */
const emit = defineEmits<{ refreshed: []; failed: [error: ApiError] }>();
const { call, loading, error } = useApi();
const confirmDiscard = useConfirmDiscard({ refresh: true });

async function refresh(): Promise<void> {
  if (loading.value || !confirmDiscard()) return;
  const result = await call((api) => api.api.refresh.$post());
  if (result !== undefined) emit('refreshed');
  else if (error.value !== null) emit('failed', error.value);
}
</script>

<template>
  <AppButton
    icon="refresh"
    :disabled="loading"
    :aria-busy="loading"
    data-testid="refresh-button"
    @click="refresh"
  >
    {{ loading ? 'Refreshing…' : 'Refresh' }}
  </AppButton>
</template>
