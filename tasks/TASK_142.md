# TASK 142 — Rejouer toutes les suites de tests (PHP et frontend) et corriger les échecs

**Origine** : Kanbai.md, TASK 073 et 074 (tests unitaires et d'intégration). Audit du 2026-11-09 : les tests PHP n'ont pas pu être exécutés (PHP absent de la machine d'audit, pas de `vendor/`).

**Priorité** : haute (préalable à toute autre tâche).

**Dépend de** : aucune.

## Constat

- Frontend : `npm test` (Vitest) passe : 85 fichiers, 902 tests ; `npx vue-tsc --noEmit` passe.
- Backend : aucun test PHP exécuté lors de l'audit ; les ✅ de `PROGRESS.md` ne sont pas revérifiés.

## Travail attendu

1. Installer les dépendances : `composer install`, puis `php bin/console doctrine:migrations:migrate --env=test`.
2. Lancer `php bin/phpunit` (et `vendor/bin/phpunit` si besoin) et noter le résultat exact (nombre de tests, échecs, skipped).
3. Corriger ou ouvrir une tâche pour chaque échec. Ne pas modifier un test pour le faire passer sans justifier dans le message de commit.
4. Lancer `vendor/bin/php-cs-fixer fix --dry-run` si installé.
5. Consigner le résultat dans `PROGRESS.md`.

## Définition de « terminé » (DoD)

- [ ] `php bin/phpunit` est exécuté ; le nombre de tests passés, échoués et ignorés est consigné dans `PROGRESS.md`.
- [ ] Tout échec est corrigé ou a une tâche dédiée référencée dans `PROGRESS.md`.
- [ ] `npm test` et `npx vue-tsc --noEmit` restent verts.
- [ ] Les tests de concurrence réels de TASK 136 sont exécutés (ou explicitement exclus avec justification).
