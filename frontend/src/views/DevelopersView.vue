<script setup lang="ts">
import { onMounted, ref } from 'vue'
import ConfirmedAction from '../components/confirm/ConfirmedAction.vue'
import { fetchCurrentDeveloper } from '../api/account'
import { deactivateDeveloper, fetchDevelopers, reactivateDeveloper, type DeveloperStatus } from '../api/developers'

const developers = ref<DeveloperStatus[]>([])
const currentId = ref<number | null>(null)
const error = ref('')

const CONSEQUENCES = [
  'Ses sessions en cours sont invalidées : il est déconnecté immédiatement.',
  'Son jeton MCP est invalidé.',
  'Ses assignations sont conservées.',
  'Ses approvals sont conservés.',
]

function message(e: unknown): string {
  return e instanceof Error ? e.message : 'Une erreur est survenue.'
}

async function reload(): Promise<void> {
  developers.value = await fetchDevelopers()
}

async function deactivate(developer: DeveloperStatus): Promise<void> {
  error.value = ''
  await deactivateDeveloper(developer.id)
  await reload()
}

async function reactivate(developer: DeveloperStatus): Promise<void> {
  error.value = ''
  try {
    await reactivateDeveloper(developer.id)
    await reload()
  } catch (e) {
    error.value = message(e)
  }
}

onMounted(async () => {
  try {
    const [me] = await Promise.all([fetchCurrentDeveloper(), reload()])
    currentId.value = me?.id ?? null
  } catch (e) {
    error.value = message(e)
  }
})
</script>

<template>
  <section data-testid="view-developers">
    <p v-if="error" data-testid="developers-error" role="alert">{{ error }}</p>

    <ul>
      <li v-for="developer in developers" :key="developer.id" data-testid="developer-row" :data-developer-id="developer.id">
        <img v-if="developer.avatar" :src="developer.avatar" alt="" width="32" height="32" data-testid="developer-avatar" />
        <strong data-testid="developer-name">{{ developer.name }}</strong>
        <span data-testid="developer-email">{{ developer.email }}</span>
        <em data-testid="developer-status">{{ developer.active ? 'Actif' : 'Désactivé' }}</em>
        <ConfirmedAction
          v-if="developer.active && developer.id !== currentId"
          trigger-label="Désactiver"
          trigger-test-id="developer-deactivate"
          :title="`Désactiver le compte de ${developer.name} ?`"
          :consequences="CONSEQUENCES"
          confirm-label="Désactiver le compte"
          :action="() => deactivate(developer)"
        />
        <button v-if="!developer.active" type="button" data-testid="developer-reactivate" @click="reactivate(developer)">Réactiver</button>
      </li>
    </ul>
  </section>
</template>
