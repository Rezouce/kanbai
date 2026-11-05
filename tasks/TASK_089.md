# TASK 089 — Interface des assignations (ajout de soi, retrait de tout assigné)

**Origine** : Kanbai.md, TASK 033 (assignations).

**Dépend de** : TASK 106 (détail de tâche), TASK 079.

## Constat

- L'API est conforme : `POST .../assignees/me` (soi-même uniquement) et `DELETE .../assignees/{devId}` (n'importe quel assigné) (`src/Controller/Api/TaskAssigneeController.php:39`, `:61`).
- `frontend/src/components/task/TaskDetail.vue:52-57` affiche la liste sans action. Le bouton « Assign » (`:120`) émet un événement sans handler.
- Aucun appel à `/api/developers/assignable` dans l'interface.

## Travail attendu

1. Dans le détail de tâche et dans le Kanban (si pertinent), bouton « M'assigner » et bouton de retrait sur chaque assigné.
2. Les comptes désactivés restent affichés comme assignés (nom et avatar), mais ne sont pas proposés dans les nouvelles listes.
3. Gérer les refus métier (tâche bloquée, sprint actif selon les règles) avec un message explicite.

## Définition de « terminé » (DoD)

- [ ] Une tâche peut avoir plusieurs assignés affichés dans l'interface.
- [ ] Tout développeur actif peut s'ajouter comme assigné depuis l'interface.
- [ ] Tout développeur actif peut retirer n'importe quel assigné.
- [ ] Les comptes désactivés restent visibles comme assignés, sans être proposés pour une nouvelle assignation.
- [ ] Tests Vitest et tests fonctionnels sur les parcours d'assignation.
