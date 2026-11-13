# TASK 176 — Textes et configuration des écrans d'authentification

**Origine** : Kanbai.md :
- TASK 012 ;
- TASK 013 (« Une invitation n'expire pas automatiquement ») ;
- TASK 014 et 015 ;
- TASK 071 (« Les messages d'erreur sont explicites ») ;
- TASK 001 (procédure de démarrage).

Audit du 2026-11-13.

**Priorité** : mineure.

**Dépend de** : aucune.

## Constat

1. `frontend/src/views/AcceptInvitationView.vue:55` affiche « Ce lien d'invitation est invalide, déjà utilisé ou expiré. ». Or une invitation n'expire jamais.
2. `frontend/src/views/LoginView.vue:18-19` remplace toute erreur par « Identifiants invalides ou compte indisponible. ». Deux informations renvoyées par le backend sont ainsi perdues :
   - le 429 de la limitation de connexion, avec son `Retry-After` ;
   - le message propre à un compte désactivé (`src/Security/JsonLoginFailureHandler.php:28-38`).
3. `AcceptInvitationView` et `ResetPasswordView` n'indiquent pas le minimum de 12 caractères imposé par le serveur (`src/Dto/InvitationAcceptanceRequest.php:20`, `src/Dto/NewPasswordRequest.php:15`). L'utilisateur ne le découvre que par un message de validation brut, en anglais.
4. `.env` fixe `DEFAULT_URI=http://localhost`, alors qu'en dev le backend tourne sur https://127.0.0.1:8000 et le frontend sur :5173. Les liens d'invitation et de réinitialisation générés en dev (`src/Service/Url/PublicUrlGenerator.php:27-29`) pointent vers un hôte où rien n'écoute. Le README ne dit pas d'ajuster `DEFAULT_URI`.
5. Le docblock de `src/Service/PasswordReset/PasswordResetRequester.php:20-23, 51-52` affirme : « Sent first: if the mailer fails, the previous link stays valid ». C'est faux :
   - `SendEmailMessage` est routé vers `async` (`config/packages/messenger.yaml`) ;
   - l'email est donc seulement mis en file, et l'ancien lien est invalidé avant l'envoi réel ;
   - `docs/deployment.md:75-79` décrit correctement ce comportement.

## Travail attendu

1. Retirer « ou expiré » du message d'invitation.
2. Dans `LoginView`, distinguer les trois cas :
   - 429 : « Trop de tentatives, réessayez dans N secondes » ;
   - compte désactivé : utiliser le message du serveur, s'il ne permet pas l'énumération (le vérifier) ;
   - identifiants invalides.
3. Afficher la contrainte « 12 caractères minimum » sous les champs mot de passe, et traduire les erreurs de validation renvoyées.
4. README, section « Local start » : indiquer de définir `DEFAULT_URI` dans `.env.local`, avec l'URL du frontend en dev.
5. Corriger le docblock de `PasswordResetRequester`.

## DoD

- [ ] Tests Vitest :
  - message du 429 ;
  - absence de « expiré » dans le message d'invitation ;
  - indication des 12 caractères.
- [ ] README et docblock corrigés.
