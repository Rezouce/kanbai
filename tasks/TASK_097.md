# TASK 097 — Transitions de statut dans l'interface

**Origine** : Kanbai.md, TASK 040 (transitions de statut), TASK 065 et 066 (règles identiques côté MCP).

**Dépend de** : TASK 096 (Kanban), TASK 106 (détail de tâche).

## Constat

- Le backend contrôle les transitions (`PUT /api/tasks/{id}/status`, `TaskStatusTransition`, auto-assignation, 409 si bloquée, réouverture refusée hors sprint actif).
- Aucun appel `PUT /api/tasks/{id}/status` dans `frontend/src/api`.
- Les boutons « Move to » existent dans `frontend/src/components/task/TaskDetail.vue:112-119` mais ce composant n'est pas monté.

## Travail attendu

1. Fonction `updateTaskStatus()` dans `frontend/src/api/tasks.ts`.
2. Contrôles de transition dans le Kanban (menu sur la carte ou boutons dans le détail) : seules les transitions autorisées par l'API sont proposées (`actions.statusTargets` fourni par la vue détaillée).
3. Passer une tâche To do en In progress sans assigné l'assigne automatiquement ; le rafraîchissement doit le montrer.
4. Messages explicites pour les refus (bloquée, transition interdite, sprint clôturé).

## Définition de « terminé » (DoD)

- [ ] To do peut passer en In progress, In progress en To do ou Done.
- [ ] Une tâche Done d'un sprint actif peut revenir en In progress ou To do.
- [ ] Une tâche Done d'un sprint clôturé ne propose aucune transition.
- [ ] Le passage de To do à In progress sans assigné ajoute automatiquement l'utilisateur comme assigné.
- [ ] Une tâche bloquée ne propose aucune transition.
- [ ] Tests Vitest sur les transitions proposées et tests fonctionnels sur le parcours.
