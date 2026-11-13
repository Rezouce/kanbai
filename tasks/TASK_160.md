# TASK 160 — Réparer le serveur de développement Vite

**Origine** : Kanbai.md TASK 001 (« L'application démarre localement avec une procédure documentée », « Le frontend et le backend communiquent correctement »). Audit du 2026-11-13.

**Priorité** : majeure. Le problème ne touche que le développement : le build servi par Symfony fonctionne. Ce bug n'a pas été reproduit pendant l'audit ; il a été déduit de la lecture de Vite et du routeur.

**Dépend de** : aucune.

## Constat

- `frontend/vite.config.ts:14` fixe `base: '/build/'` sans condition, donc aussi pour `npm run dev`.
- Le routeur utilise `createWebHistory('/')` (`frontend/src/router.ts:31`).
- Avec `npm run dev`, Vite redirige `/` vers `/build/` (302). Le routeur reçoit alors le chemin `/build/`, qu'aucune route ne reconnaît : la vue centrale reste vide après la connexion.
- Recharger une route profonde (`http://localhost:5173/backlog`, `/tasks/1`, `/invitations/<token>`, `/reset-password/<token>`) renvoie la 404 de Vite.
- Or `README.md:39-46` demande d'ouvrir http://localhost:5173.

## Travail attendu

1. N'appliquer `base: '/build/'` qu'au build : utiliser `command === 'build' ? '/build/' : '/'` dans `defineConfig(({ command, mode }) => …)`.
2. Vérifier le proxy `/api` et la redirection des routes SPA en dev (le fallback HTML de Vite).
3. Si le chemin a changé, ajuster `README.md`.

## DoD

- [ ] Avec `npm run dev`, http://localhost:5173/ affiche l'écran de connexion. Après connexion, `/backlog` affiche le backlog.
- [ ] Recharger http://localhost:5173/tasks/1 sert l'application.
- [ ] `npm run build` produit toujours `public/build/` avec des assets sous `/build/`, servis par `SpaController` (`SpaControllerTest` vert).
