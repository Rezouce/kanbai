# TASK 090 — Interface de changement d'équipe d'une tâche

**Origine** : Kanbai.md, TASK 032 (changement d'équipe d'une tâche).

**Dépend de** : TASK 106 (détail de tâche), TASK 084 (types associés aux équipes).

## Constat

- Le backend est conforme : `POST /api/tasks/{id}/team`, refusé en sprint actif, type à choisir si non associé, tête du backlog de la nouvelle équipe (`src/Service/Task/TaskTeamChange.php:72-168`, `src/Controller/Api/TaskTeamController.php:48`).
- `frontend/src/components/task/TaskDetail.vue:127` émet `change-team`, mais aucun parent n'écoute et aucun appel n'existe côté frontend.

## Travail attendu

1. Action « Changer d'équipe » dans le détail de tâche, réservée aux tâches hors sprint actif.
2. Dialogue : choix de la nouvelle équipe active ; si le type courant n'est pas associé à cette équipe, obliger le choix d'un type parmi ceux associés.
3. Appel API et mise à jour de la vue (la tâche quitte le backlog courant).

## Définition de « terminé » (DoD)

- [ ] Une tâche en backlog peut changer d'équipe depuis l'interface.
- [ ] Une tâche en sprint actif ne propose pas l'action (et le backend la refuse).
- [ ] Le type doit être choisi parmi les types de la nouvelle équipe si nécessaire.
- [ ] Le projet reste inchangé et la tâche se retrouve en tête du nouveau backlog.
- [ ] Tests Vitest et test fonctionnel du parcours.
