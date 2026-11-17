<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { AuthApiError, acceptInvitation, fetchInvitation } from '../api/auth'
import { passwordErrorMessage } from '../api/authMessages'

const token = String(useRoute().params.token)

const email = ref('')
const name = ref('')
const password = ref('')
const avatar = ref<File | null>(null)
const invalid = ref(false)
const created = ref(false)
const error = ref('')
const loadError = ref(false)

onMounted(async () => {
  try {
    email.value = (await fetchInvitation(token)).email
  } catch (e) {
    if (e instanceof AuthApiError && e.status === 404) {
      invalid.value = true
    } else {
      loadError.value = true
    }
  }
})

function pickAvatar(event: Event): void {
  avatar.value = (event.target as HTMLInputElement).files?.[0] ?? null
}

async function submit(): Promise<void> {
  error.value = ''
  if (name.value.trim() === '' || password.value.trim() === '') {
    error.value = 'Le nom et le mot de passe sont obligatoires.'
    return
  }
  try {
    await acceptInvitation(token, name.value.trim(), password.value, avatar.value)
    created.value = true
  } catch (e) {
    if (e instanceof AuthApiError && e.status === 404) {
      invalid.value = true
    } else {
      error.value = passwordErrorMessage(e, 'Impossible de créer le compte.')
    }
  }
}
</script>

<template>
  <section data-testid="view-accept-invitation">
    <h2>Création de compte</h2>
    <p v-if="invalid" data-testid="invitation-invalid" role="alert">Ce lien d'invitation est invalide ou déjà utilisé.</p>
    <p v-else-if="loadError" data-testid="load-error" role="alert">Impossible de vérifier ce lien pour le moment. Veuillez réessayer plus tard.</p>
    <div v-else-if="created" data-testid="account-created">
      <p>Votre compte est créé. Votre jeton MCP est disponible dans les paramètres du compte une fois connecté.</p>
      <RouterLink data-testid="login-link" to="/login">Se connecter</RouterLink>
    </div>
    <form v-else-if="email" data-testid="account-creation-form" @submit.prevent="submit">
      <label>Email <input :value="email" data-testid="invitation-email" type="email" readonly /></label>
      <label>Nom <input v-model="name" data-testid="account-name" type="text" required /></label>
      <label>Mot de passe <input v-model="password" data-testid="account-password" type="password" required minlength="12" aria-describedby="account-password-hint" autocomplete="new-password" /></label>
      <p id="account-password-hint" data-testid="account-password-hint">12 caractères minimum</p>
      <label>Avatar <input data-testid="account-avatar" type="file" accept="image/png,image/jpeg,image/gif,image/webp" @change="pickAvatar" /></label>
      <button type="submit">Créer mon compte</button>
      <p v-if="error" data-testid="account-creation-error" role="alert">{{ error }}</p>
    </form>
  </section>
</template>
