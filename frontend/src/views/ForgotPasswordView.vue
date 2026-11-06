<script setup lang="ts">
import { ref } from 'vue'
import { requestPasswordReset } from '../api/auth'

const email = ref('')
const sent = ref(false)
const error = ref('')

async function submit(): Promise<void> {
  error.value = ''
  try {
    await requestPasswordReset(email.value.trim())
    sent.value = true
  } catch {
    error.value = 'Saisissez une adresse e-mail valide.'
  }
}
</script>

<template>
  <section data-testid="view-forgot-password">
    <h2>Mot de passe oublié</h2>
    <p v-if="sent" data-testid="password-reset-confirmation" role="status">Si un compte actif utilise cette adresse, un lien de réinitialisation vient de lui être envoyé.</p>
    <form v-else data-testid="password-reset-request-form" @submit.prevent="submit">
      <label>Email <input v-model="email" data-testid="password-reset-email" type="text" /></label>
      <button type="submit">Envoyer le lien</button>
      <p v-if="error" data-testid="password-reset-request-error" role="alert">{{ error }}</p>
    </form>
    <p><RouterLink to="/login">Retour à la connexion</RouterLink></p>
  </section>
</template>
