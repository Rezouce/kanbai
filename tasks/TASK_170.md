# TASK 170 — Affichage du blocage et actions depuis le Kanban

**Origine** : Kanbai.md :
- TASK 041 : « Le blocage remplace visuellement le statut actuel » ;
- TASK 040 : « Permettre de déplacer les tâches entre To do, In progress et Done » ;
- TASK 039 et 042.

Audit du 2026-11-13.

**Priorité** : mineure. Ergonomie ; les règles métier sont respectées.

**Dépend de** : aucune.

## Constat

1. **Le backlog affiche le statut à côté du blocage.**
   - Dans le backlog, une tâche bloquée affiche à la fois son statut (« To do », « In progress ») et le badge « Blocked » (`frontend/src/views/BacklogView.vue:918-920`).
   - Le détail, lui, remplace bien le statut par « Blocked » (`TaskDetail.vue:93`).
2. **Le Kanban ne permet pas de changer le statut.**
   - Le menu d'une carte ne propose que « Ouvrir la tâche » et « Bloquer » (`frontend/src/views/KanbanView.vue:135-138`) : pour changer de statut, il faut passer par le détail.
   - Le déblocage n'est pas non plus accessible depuis la carte.
   - La DoD « changement de statut distinct du réordonnancement » est respectée, mais la description de la TASK 040 n'est pas réalisable depuis le tableau.

## Travail attendu

1. Dans le backlog, afficher « Blocked » à la place du statut pour une tâche bloquée, comme dans le détail.
2. Dans le menu de carte du Kanban, ajouter :
   - les transitions autorisées (`statusTargets`, déjà calculées par le serveur dans le détail) ;
   - « Débloquer », avec le même dialogue à trois options que le détail (`UnblockTaskAction.vue`).

   Pas de glisser-déposer (DoD 039).

   Si les cartes ne portent pas encore `statusTargets`, les ajouter au JSON du Kanban, ou charger le détail à l'ouverture du menu.

## DoD

- [ ] Test Vitest : une tâche bloquée dans le backlog n'affiche que « Blocked ».
- [ ] Test Vitest : depuis le menu d'une carte, passer une tâche de To do à In progress appelle `PUT /api/tasks/{id}/status` et déplace la carte.
- [ ] Test Vitest : « Débloquer » ouvre le dialogue à trois options.
