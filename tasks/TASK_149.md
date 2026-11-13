# TASK 149 — Ajouter la déconnexion et gérer la perte de session

**Origine** : Kanbai.md TASK 012 (« Les sessions sont sécurisées »), TASK 017 (« La désactivation invalide immédiatement les sessions existantes »). Audit du 2026-11-13.

**Priorité** : majeure.

**Dépend de** : aucune.

## Constat

- **Déconnexion absente de l'interface.**
  - La route `POST /api/logout` existe (réponse 204, `App\Security\JsonLogoutListener`).
  - Aucun code de production du frontend ne l'appelle : seuls les specs et `frontend/src/testing/fakeAuthBackend.ts` l'utilisent.
  - `frontend/src/App.vue` n'a pas de bouton de déconnexion.
- **Pas de gestion globale du 401.**
  - Seul `fetchMe()` (`frontend/src/api/account.ts:24-30`) traite le 401.
  - Quand la session est invalidée côté serveur (compte désactivé, mot de passe réinitialisé ailleurs), `App.vue` garde `developer` en mémoire.
  - La navigation reste alors affichée, et chaque vue montre « Authentication required. » au lieu de revenir à l'écran de connexion.

## Travail attendu

1. Ajouter la déconnexion :
   - une fonction `logout()` dans `frontend/src/api/auth.ts`, qui appelle `POST /api/logout` ;
   - un bouton « Se déconnecter » dans l'en-tête de `App.vue` ;
   - après la déconnexion, vider l'état côté client (développeur et équipe sélectionnée en mémoire ; état des filtres en `sessionStorage`, si pertinent), puis revenir à `/login`.
2. Centraliser la détection du 401 sur les appels `/api`, par un wrapper `fetch` commun ou un intercepteur dans les modules `api/*` :
   - sur un 401 alors qu'une session était ouverte, réinitialiser l'état et rediriger vers la connexion ;
   - afficher un message (« Votre session a expiré ou votre compte a été désactivé ») ;
   - ne pas appliquer ce traitement au 401 renvoyé par `POST /api/login` lui-même.

## DoD

- [ ] Test Vitest : un clic sur « Se déconnecter » appelle `POST /api/logout`, revient à l'écran de connexion et masque la navigation.
- [ ] Test Vitest : quand une vue reçoit un 401, l'application revient à l'écran de connexion et affiche le message.
- [ ] Le test fonctionnel existant `AccountDeactivationApiTest` reste vert ; aucun changement backend n'est requis.
