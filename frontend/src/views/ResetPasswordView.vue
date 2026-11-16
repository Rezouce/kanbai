<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { AuthApiError, checkPasswordReset, resetPassword } from '../api/auth'
import { passwordErrorMessage } from '../api/authMessages'

const token = String(useRoute().params.token)

const password = ref('')
const valid = ref(false)
const invalid = ref(false)
const done = ref(false)
const error = ref('')
const loadError = ref(false)

onMounted(async () => {
  try {
    await checkPasswordReset(token)
    valid.value = true
  } catch (e) {
    if (e instanceof AuthApiError && e.status === 404) {
      invalid.value = true
    } else {
      loadError.value = true
    }
  }
})

async function submit(): Promise<void> {
  error.value = ''
  if (password.value.trim() === '') {
    error.value = 'Le mot de passe est obligatoire.'
    return
  }
  try {
    await resetPassword(token, password.value)
    done.value = true
  } catch (e) {
    if (e instanceof AuthApiError && e.status === 404) {
      invalid.value = true
    } else {
      error.value = passwordErrorMessage(e, 'Impossible de changer le mot de passe.')
    }
  }
}
</script>

<template>
  <section data-testid="view-reset-password">
    <h2>Nouveau mot de passe</h2>
    <p v-if="invalid" data-testid="password-reset-invalid" role="alert">Ce lien de réinitialisation est invalide ou déjà utilisé.</p>
    <p v-else-if="loadError" data-testid="load-error" role="alert">Impossible de vérifier ce lien pour le moment. Veuillez réessayer plus tard.</p>
    <div v-else-if="done" data-testid="password-reset-success">
      <p>Votre mot de passe a été remplacé.</p>
      <RouterLink data-testid="login-link" to="/login">Se connecter</RouterLink>
    </div>
    <form v-else-if="valid" data-testid="new-password-form" @submit.prevent="submit">
      <label>Nouveau mot de passe <input v-model="password" data-testid="new-password" type="password" minlength="12" aria-describedby="new-password-hint" autocomplete="new-password" /></label>
      <p id="new-password-hint" data-testid="new-password-hint">12 caractères minimum</p>
      <button type="submit">Enregistrer</button>
      <p v-if="error" data-testid="password-reset-error" role="alert">{{ error }}</p>
    </form>
  </section>
</template>
