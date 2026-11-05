# TASK 096 — Écran Kanban par équipe et sprint actif

**Origine** : Kanbai.md, TASK 039 (Kanban par équipe et sprint actif).

**Dépend de** : TASK 079 (routage), TASK 094 (tags), TASK 097 (transitions), TASK 103 (filtres).

## Constat

- Le backend est conforme : `GET /api/teams/{id}/kanban` avec filtres répétables (`src/Service/Task/Kanban.php`, `src/Repository/TaskRepository.php:171`).
- Aucun composant Kanban. `fetchKanban` (`frontend/src/api/kanban.ts:69`) n'est appelé nulle part. Section « Kanban » vide (`frontend/src/App.vue:111-121`).

## Travail attendu

1. Tableau Kanban à trois colonnes fixes : To do, In progress, Done. Pas de colonne « Blocked ».
2. Affiche les tâches du sprint actif de l'équipe sélectionnée, Done inclus. Si aucun sprint actif, un message l'indique.
3. Ordre des cartes : celui du backlog (position), sans drag-and-drop entre ou dans les colonnes.
4. Carte : titre, projet, type, assignés, story points, tags Ready for work et Blocked. Le commentaire de blocage n'apparaît pas sur la carte (TASK 041).
5. Changement de statut via les actions de TASK 097, distinct du réordonnancement.
6. Les filtres (TASK 103) sont disponibles.

## Définition de « terminé » (DoD)

- [ ] Le Kanban affiche les tâches du sprint actif de l'équipe sélectionnée, Done inclus.
- [ ] Les trois colonnes sont fixes et il n'y a pas de glisser-déposer pour réordonner.
- [ ] L'ordre des cartes reprend celui du backlog.
- [ ] Le Kanban est filtrable.
- [ ] Tests Vitest sur le rendu des colonnes et test fonctionnel sur le contenu.
