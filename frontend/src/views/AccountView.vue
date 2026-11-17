<script setup lang="ts">
import { inject, onBeforeUnmount, onMounted, ref, type Ref } from 'vue'
import {
  CURRENT_DEVELOPER_KEY,
  fetchAccountSettings,
  renameAccount,
  uploadAvatar,
  type AccountSettings,
  type CurrentDeveloper,
} from '../api/account'

const shellDeveloper = inject<Ref<CurrentDeveloper | null> | null>(CURRENT_DEVELOPER_KEY, null)
const settings = ref<AccountSettings | null>(null)
const name = ref('')
const avatarUrl = ref<string | null>(null)
const file = ref<File | null>(null)
const previewUrl = ref<string | null>(null)
const error = ref('')
const copied = ref(false)

function message(e: unknown): string {
  return e instanceof Error ? e.message : 'Une erreur est survenue.'
}

function clearPreview(): void {
  if (previewUrl.value) {
    URL.revokeObjectURL(previewUrl.value)
  }
  previewUrl.value = null
  file.value = null
}

function chooseFile(event: Event): void {
  const chosen = (event.target as HTMLInputElement).files?.[0] ?? null
  clearPreview()
  if (chosen) {
    file.value = chosen
    previewUrl.value = URL.createObjectURL(chosen)
  }
}

async function saveName(): Promise<void> {
  error.value = ''
  try {
    const updated = await renameAccount(name.value)
    name.value = updated.name
    if (shellDeveloper?.value) {
      shellDeveloper.value = { ...shellDeveloper.value, name: updated.name }
    }
  } catch (e) {
    error.value = message(e)
  }
}

async function saveAvatar(): Promise<void> {
  if (!file.value) {
    return
  }
  error.value = ''
  try {
    const updated = await uploadAvatar(file.value)
    avatarUrl.value = updated.avatar
    clearPreview()
  } catch (e) {
    error.value = message(e)
  }
}

async function copyToken(): Promise<void> {
  if (!settings.value) {
    return
  }
  error.value = ''
  try {
    await navigator.clipboard.writeText(settings.value.mcpToken)
    copied.value = true
  } catch {
    error.value = 'Impossible de copier le jeton.'
  }
}

onMounted(async () => {
  try {
    settings.value = await fetchAccountSettings()
    name.value = settings.value.name
    avatarUrl.value = settings.value.avatar
  } catch (e) {
    error.value = message(e)
  }
})

onBeforeUnmount(clearPreview)
</script>

<template>
  <section data-testid="view-account">
    <p v-if="error" role="alert">{{ error }}</p>

    <form @submit.prevent>
      <label>
        Nom
        <input v-model="name" data-testid="account-name" />
      </label>
      <button type="submit" data-testid="account-name-submit" @click.prevent="saveName">Enregistrer le nom</button>
    </form>

    <div>
      <img v-if="avatarUrl" :src="avatarUrl" alt="Avatar actuel" width="64" height="64" data-testid="account-avatar" />
      <img v-if="previewUrl" :src="previewUrl" alt="Aperçu du nouvel avatar" width="64" height="64" data-testid="account-avatar-preview" />
      <label>
        Avatar
        <input type="file" accept="image/png,image/jpeg,image/gif,image/webp" data-testid="account-avatar-input" @change="chooseFile" />
      </label>
      <button type="button" data-testid="account-avatar-submit" @click="saveAvatar">Envoyer l'avatar</button>
    </div>

    <p>
      Email :
      <input :value="settings?.email ?? ''" readonly aria-label="Email" data-testid="account-email" />
    </p>

    <p>
      Jeton MCP :
      <input :value="settings?.mcpToken ?? ''" readonly aria-label="Jeton MCP" data-testid="account-mcp-token" />
      <button type="button" data-testid="account-mcp-token-copy" @click="copyToken">Copier</button>
      <span v-if="copied">Copié</span>
    </p>
  </section>
</template>
