<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { fetchHealth } from './api/health'

const apiStatus = ref('loading')
const databaseStatus = ref('loading')

onMounted(async () => {
  try {
    const health = await fetchHealth()
    apiStatus.value = health.status
    databaseStatus.value = health.database
  } catch {
    apiStatus.value = 'error'
    databaseStatus.value = 'unknown'
  }
})
</script>

<template>
  <main>
    <h1>Kanbai</h1>
    <dl>
      <dt>API</dt>
      <dd data-testid="api-status">{{ apiStatus }}</dd>
      <dt>Database</dt>
      <dd data-testid="database-status">{{ databaseStatus }}</dd>
    </dl>
  </main>
</template>
