<script setup lang="ts">
import { ref } from 'vue'
import { AuthApiError, inviteDeveloper } from '../api/auth'

const email = ref('')
const success = ref('')
const error = ref('')

async function submit(): Promise<void> {
  success.value = ''
  error.value = ''
  const invited = email.value.trim()
  try {
    await inviteDeveloper(invited)
    success.value = `Invitation envoyée à ${invited}.`
    email.value = ''
  } catch (e) {
    if (e instanceof AuthApiError && e.status === 409) {
      error.value = 'Un compte existe déjà pour cette adresse email.'
    } else if (e instanceof AuthApiError && e.status === 422) {
      error.value = 'Adresse email invalide.'
    } else {
      error.value = "Impossible d'envoyer l'invitation."
    }
  }
}
</script>

<template>
  <section data-testid="view-invite">
    <form data-testid="invitation-form" @submit.prevent="submit">
      <label>Email du développeur <input v-model="email" data-testid="invitation-email-input" type="text" /></label>
      <button type="submit">Inviter</button>
    </form>
    <p v-if="success" data-testid="invitation-success" role="status">{{ success }}</p>
    <p v-if="error" data-testid="invitation-error" role="alert">{{ error }}</p>
  </section>
</template>
