# TASK 130 — Imposer en base les contraintes de règles type/équipe et de statut

**Origine** : Kanbai.md, TASK 006 (validation côté backend ; statut initial To do), 007 (nombre d'approvals entier ≥ 0). Audit du 2026-11-09.

**Priorité** : moyenne.

**Dépend de** : aucune.

## Constat

- `TeamTaskType.php` : la validation `required_approvals >= 0` n'existe qu'en PHP (`TeamTaskType.php:638-645`). Aucune contrainte `CHECK` en base (migration `20261102112436`, ligne 30).
- `task.status` est `NOT NULL` sans valeur par défaut en base (migration `20261102105213`, ligne 23) ; le statut initial « To do » n'existe que via `Task.php:79`. Un `INSERT` SQL direct ne reçoit pas le statut initial.

## Travail attendu

1. Ajouter une migration Doctrine (jamais de SQL à la main, cf. AGENTS.md) : `CHECK (required_approvals >= 0)` sur `team_task_type`.
2. Ajouter, si le modèle le permet, une valeur par défaut `'To do'` pour `task.status` en base, ou au minimum documenter que l'insertion passe par le service.
3. Vérifier que la migration est réversible et qu'elle ne casse pas les données existantes (requête de contrôle avant migration).

## Définition de « terminé » (DoD)

- [ ] Une insertion SQL ou un `flush` contournant PHP avec `required_approvals = -1` échoue (test d'intégration).
- [ ] Un statut de tâche par défaut est garanti (test ou décision documentée).
- [ ] La migration passe sur base vide et sur base peuplée (`doctrine:migrations:migrate` et `down`).
- [ ] Le schéma passe `doctrine:schema:validate`.
