# TASK 080 — Écrans d'authentification, invitation, création de compte et réinitialisation

**Origine** : Kanbai.md, TASK 012 (connexion), 013 (invitation), 014 (création de compte), 015 (réinitialisation du mot de passe).

**Dépend de** : TASK 079 (routage).

## Constat

Le backend est complet (`/api/login`, `/api/logout`, `/api/me`, `POST /api/invitations`, `GET /api/invitations/{token}`, création de compte, demande et validation de réinitialisation). En revanche, aucun écran ne les utilise :

- Aucune page de connexion dans `frontend/src`.
- Aucune page d'acceptation d'invitation ni de création de compte. La spec demande que l'invitation « permette d'accéder à une page de création de compte » (TASK 013).
- Aucune page de demande de réinitialisation ni de saisie du nouveau mot de passe (TASK 015).
- Aucun client API pour `/api/invitations`, `/api/password-resets`, `/api/developers` (hors lecture).
- Aucune action d'invitation dans l'interface (formulaire d'envoi d'invitation).

**Liens e-mail cassés** :

- `src/Service/Invitation/InvitationSender.php:75` génère `invitations/<token>`.
- `src/Service/PasswordReset/PasswordResetRequester.php:68` génère `reset-password/<token>`.

Ces routes SPA n'existent pas : les liens reçus par e-mail ne mènent nulle part.

## Travail attendu

1. Page de connexion (email et mot de passe). Affiche l'erreur générique pour un identifiant incorrect ou un compte désactivé, sans distinguer les deux cas.
2. Formulaire d'invitation accessible à tout développeur connecté (saisie d'un email, message de succès, renvoi possible d'une invitation en attente si l'API le permet).
3. Page d'acceptation `/invitations/:token` : nom obligatoire, mot de passe obligatoire, avatar optionnel. L'email invité est affiché en lecture seule. Gérer les erreurs « lien invalide ou déjà utilisé ».
4. Page de demande de réinitialisation (email) et page `/reset-password/:token` (nouveau mot de passe). Le message de confirmation d'envoi est identique que l'adresse existe ou non.
5. Corriger les liens e-mail : soit les pages ci-dessus sont montées sur ces routes exactes, soit les templates d'e-mail et le générateur d'URL sont alignés sur les routes réelles. Ajouter un test qui vérifie que l'URL générée correspond à une route SPA.

## Définition de « terminé » (DoD)

- [ ] Un développeur actif peut se connecter depuis l'interface ; un compte désactivé est refusé avec un message clair.
- [ ] Un développeur connecté peut inviter une adresse email depuis l'interface.
- [ ] L'e-mail d'invitation ouvre une page de création de compte fonctionnelle.
- [ ] La création de compte affiche le jeton MCP généré (ou renvoie vers les paramètres) et active le compte.
- [ ] Un lien d'invitation déjà utilisé ou invalidé affiche un refus explicite.
- [ ] Le lien de réinitialisation reçu par e-mail ouvre la page de saisie et n'est utilisable qu'une fois.
- [ ] Les liens générés par le backend correspondent à des routes SPA existantes (test automatisé).
- [ ] Tests Vitest sur les formulaires et tests fonctionnels Symfony sur les liens générés.
