# TASK 098 — Blocage et déblocage dans l'interface

**Origine** : Kanbai.md, TASK 041 (blocage), 042 (déblocage), 043 (restrictions des tâches bloquées).

**Dépend de** : TASK 096 (Kanban), TASK 106 (détail de tâche).

## Constat

1. **Blocage** : `TaskDetail.vue:125` émet `block` sans saisie de commentaire. Aucun appel `POST /api/tasks/{id}/block`. Le backend refuse pourtant un commentaire vide (`src/Service/Task/TaskBlocking.php:49-51`).
2. **Déblocage** : `TaskDetail.vue:126` émet `unblock` sans prompt. `frontend/src/components/confirm/sensitiveOperations.ts:77-81` fournit seulement un texte. Aucun composant ne propose « s'assigner / remplacer l'assigné / annuler ». Aucun appel `POST /api/tasks/{id}/unblock`. Le backend attend `{"assignment": null|"self"|"replace_first"}` et renvoie `409 assignment_choice_required` si le choix manque (`src/Service/Task/TaskUnblocking.php:62-72`).
3. **Restrictions** : le backend refuse les changements de statut et d'assignés sur une tâche bloquée, mais l'interface ne peut pas montrer ces restrictions tant que le détail n'est pas monté.

## Travail attendu

1. Action « Bloquer » (Kanban et détail) : dialogue avec zone de commentaire obligatoire, désactivation de la validation tant qu'il est vide. Appel `POST /api/tasks/{id}/block`.
2. Action « Débloquer » : si l'utilisateur est assigné, proposer le déblocage simple. Sinon, afficher un prompt à trois choix : « M'assigner », « Remplacer le premier assigné », « Annuler ». Si la tâche a plusieurs assignés, indiquer que le remplacement ne concerne que le premier. Appel `POST /api/tasks/{id}/unblock` avec le choix.
3. Pendant le blocage, masquer les actions de statut et d'assignation, le blocage remplaçant visuellement le statut. Le commentaire de blocage est visible dans le détail et l'historique, pas sur la carte.
4. Afficher l'historique des cycles de blocage (TASK 106).

## Définition de « terminé » (DoD)

- [ ] Une tâche To do ou In progress dans un sprint actif peut être bloquée depuis l'interface.
- [ ] Le blocage exige un commentaire non vide.
- [ ] Une tâche Done ne propose pas le blocage.
- [ ] Le déblocage affiche les trois options quand l'utilisateur n'est pas assigné.
- [ ] Le remplacement ne touche que le premier assigné et ne supprime pas les autres.
- [ ] La tâche retrouve son statut antérieur après déblocage.
- [ ] Tests Vitest sur les dialogues et tests fonctionnels sur les règles.
