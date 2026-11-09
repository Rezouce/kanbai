# TASK 132 — Décider et documenter la protection CSRF des routes authentifiées

**Origine** : Kanbai.md, TASK 012 (sessions sécurisées). Audit du 2026-11-09. **Décision technique** : défense en profondeur.

**Priorité** : basse.

**Dépend de** : aucune.

## Constat

- Aucun jeton CSRF sur les `POST`/`PATCH`/`DELETE` authentifiés par session.
- `PROGRESS.md` (ligne 38) indique « Pas de CSRF (SameSite=lax + JSON) ». Le test `AuthenticationTest.php:245-256` ne vérifie que `HttpOnly` et `SameSite`.

## Travail attendu

1. Évaluer l'option la plus simple : vérifier que toutes les requêtes mutantes exigent `Content-Type: application/json` (rejet des formulaires `application/x-www-form-urlencoded`, qui sont la cible classique du CSRF), et que l'API refuse les requêtes sans cet en-tête.
2. Si le contrôle n'est pas en place, l'ajouter dans un listener sur les requêtes mutantes de `/api`.
3. Si on choisit de ne pas ajouter de jeton CSRF, documenter la décision dans `docs/architecture.md`.

## Définition de « terminé » (DoD)

- [ ] Un `POST /api/tasks` avec `Content-Type: application/x-www-form-urlencoded` et cookie de session est refusé (test Symfony).
- [ ] Les requêtes JSON valides fonctionnent (non-régression).
- [ ] La décision et son justificatif sont dans `docs/architecture.md`.
