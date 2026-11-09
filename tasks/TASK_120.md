# TASK 120 — Vérifier qu'un assigné désactivé ne peut pas débloquer une tâche

**Origine** : Kanbai.md, TASK 017 (désactivation : le compte désactivé n'accède plus), 042 (si le seul assigné est désactivé, un autre développeur peut prendre sa place), 043. Audit du 2026-11-09. **À confirmer** : point relevé par lecture, non reproduit.

**Priorité** : moyenne.

**Dépend de** : aucune.

## Constat

- `src/Service/Task/TaskUnblocking.php:62-72` vérifie l'activité de l'acteur seulement pour prendre une assignation, pas pour débloquer.
- Si un compte désactivé peut encore appeler `POST /api/tasks/{id}/unblock`, il peut débloquer la tâche, ce qui viole TASK 017.
- La protection repose sur `DeveloperUserChecker` (`src/Security/DeveloperUserChecker.php:24-29`) ; il faut vérifier qu'elle s'applique aussi aux requêtes avec session existante.

## Travail attendu

1. Reproduire : créer un assigné, bloquer la tâche, désactiver le compte, appeler `POST /unblock` avec la session d'avant désactivation.
2. Si la requête passe : refuser avec 403 pour un compte désactivé, et vérifier que la session est bien invalidée (TASK 017).
3. Dans tous les cas, ajouter le contrôle d'activité dans `TaskUnblocking`, pas seulement dans le firewall.
4. Vérifier de même : blocage, changement de statut, assignation, approbation, commentaire.

## Définition de « terminé » (DoD)

- [ ] Un compte désactivé avec session active reçoit 401 ou 403 sur `unblock` (test Symfony).
- [ ] Le même compte reçoit un refus sur blocage, changement de statut et assignation (tests Symfony).
- [ ] Un autre développeur actif peut débloquer selon les règles TASK 042 (non-régression).
- [ ] Le rapport de vérification (reproduit ou non) est consigné dans `PROGRESS.md`.
