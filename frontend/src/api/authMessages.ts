import { AuthApiError } from './auth'

/** Message of the backend for a deactivated account (docs/api.md), only sent once the password is verified. */
const ACCOUNT_DEACTIVATED = 'This account has been deactivated.'

/** French message shown on the login screen for a failed POST /api/login. */
export function loginErrorMessage(error: unknown): string {
  if (!(error instanceof AuthApiError)) {
    return 'Connexion impossible pour le moment. Réessayez plus tard.'
  }
  if (error.status === 429) {
    return error.retryAfter === null
      ? 'Trop de tentatives de connexion, réessayez plus tard.'
      : `Trop de tentatives de connexion, réessayez dans ${error.retryAfter} secondes.`
  }
  if (error.status === 401) {
    return error.message === ACCOUNT_DEACTIVATED ? 'Ce compte a été désactivé.' : 'Identifiants invalides.'
  }

  return 'Connexion impossible pour le moment. Réessayez plus tard.'
}

/** French message for a password validation error returned by the server (or a generic one). */
export function passwordErrorMessage(error: unknown, fallback: string): string {
  if (!(error instanceof AuthApiError)) {
    return fallback
  }
  const tooShort = /^This value is too short\. It should have (\d+) characters? or more\.$/.exec(error.message)
  if (tooShort !== null) {
    return `Le mot de passe doit contenir au moins ${tooShort[1]} caractères.`
  }
  if (error.message === 'This value should not be blank.') {
    return 'Le mot de passe est obligatoire.'
  }
  if (error.message.startsWith('This value is too long.')) {
    return 'Le mot de passe est trop long.'
  }

  return fallback
}
