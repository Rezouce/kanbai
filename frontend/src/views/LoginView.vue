<script setup lang="ts">
import { ref } from 'vue'
import { login } from '../api/auth'
import { loginErrorMessage } from '../api/authMessages'

const emit = defineEmits<{ loggedIn: [] }>()

const email = ref('')
const password = ref('')
const error = ref('')
const busy = ref(false)

async function submit(): Promise<void> {
  error.value = ''
  busy.value = true
  try {
    await login(email.value, password.value)
    emit('loggedIn')
  } catch (e) {
    error.value = loginErrorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section data-testid="view-login">
    <h2>Connexion</h2>
    <form data-testid="login-form" @submit.prevent="submit">
      <label>Email <input v-model="email" data-testid="login-email" type="email" autocomplete="username" /></label>
      <label>Mot de passe <input v-model="password" data-testid="login-password" type="password" autocomplete="current-password" /></label>
      <button type="submit" :disabled="busy">Se connecter</button>
      <p v-if="error" data-testid="login-error" role="alert">{{ error }}</p>
    </form>
    <p><RouterLink data-testid="forgot-password-link" to="/forgot-password">Mot de passe oublié ?</RouterLink></p>
  </section>
</template>
