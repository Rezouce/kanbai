# TASK 102 — Consultation des sprints clôturés et historique de tâche (interface)

**Origine** : Kanbai.md, TASK 055 (consultation des sprints clôturés), TASK 056 (historique des tâches).

**Dépend de** : TASK 079, TASK 106 (détail de tâche).

## Constat

- Le backend est conforme (`ClosedSprintConsultation`, `GET /api/sprints/{id}`, `TaskHistoryController`).
- `ClosedSprintView.vue` et `fetchClosedSprint` existent, mais la section « Sprints clôturés » est vide (`frontend/src/App.vue:16`, `:111-121`).
- `TaskHistory.vue` n'est rendu que par `TaskDetail.vue`, lui-même non monté.

## Travail attendu

1. Liste des sprints clôturés de l'équipe sélectionnée ; ouverture d'un sprint pour voir ses tâches, les données propres à chaque occurrence (statut initial et final, story points initiaux et révisés, commentaires de clôture), et les tâches archivées.
2. Aucune action de réouverture.
3. Dans le détail de tâche (TASK 106) : liste des sprints auxquels la tâche a participé, avec ses données par participation, et les cycles de blocage et déblocage.

## Définition de « terminé » (DoD)

- [ ] Un sprint clôturé peut être consulté depuis la navigation.
- [ ] Ses tâches et les données propres à chaque occurrence sont affichées.
- [ ] Les commentaires et données de clôture sont consultables.
- [ ] Les tâches archivées restent consultables dans ce sprint.
- [ ] Aucune action ne permet de rouvrir un sprint.
- [ ] Le détail d'une tâche expose son historique de sprints et de blocages.
- [ ] Tests Vitest et tests fonctionnels sur la consultation.
