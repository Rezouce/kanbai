# TASK 199 — Interface : refus traduits et actions incohérentes avec le serveur

**Origine** : Kanbai.md TASK 030 (« Seul l'auteur peut modifier son commentaire »), TASK 041 (« Le blocage remplace visuellement le statut actuel »), TASK 042 et 043, TASK 070 (« Les actions disponibles respectent le statut et les règles de modification »), TASK 071 (« Les messages d'erreur sont explicites »). Décisions §15 TASK 148 et TASK 188. Audit de conformité du 2026-11-17.

**Priorité** : mineure.

**Dépend de** : aucune. TASK 194 touche aussi `UnblockTaskAction.vue` : ne pas confier en parallèle.

## Constat

1. **Refus non traduits**
   - Où : `frontend/src/components/task/UnblockTaskAction.vue` (vers la ligne 57, `error.value = e.message`), `frontend/src/components/confirm/ConfirmedAction.vue` (vers la ligne 51, utilisé notamment par `BlockTaskAction`), `frontend/src/views/TaskDetailView.vue` (vers les lignes 82, 184, 273 et 297 : assignations, changement d'équipe, autres actions).
   - Ces écrans n'appellent pas `apiErrorLabel` : un refus porteur d'un `code` connu s'affiche avec le message anglais du serveur.
   - Scénario : une tâche est archivée pendant que la boîte « Débloquer » est ouverte. On obtient « … is archived … » au lieu de « La tâche « X » est archivée : elle est en lecture seule. ».
   - Attention : certains appelants de `ConfirmedAction` traduisent déjà avant de lever (BacklogView, TASK 188) ; ne pas traduire deux fois.
2. **L'éditeur de tâche annonce « Un nouveau projet sera créé » alors que c'est interdit**
   - Où : `frontend/src/components/project/ProjectAutocomplete.vue` (vers les lignes 112, 184 à 190 et 269), réutilisé par `frontend/src/components/task/TaskContentEditor.vue` (vers la ligne 136).
   - Scénario : en modifiant une tâche, l'utilisateur tape un nom inconnu. « Un nouveau projet « X » sera créé » s'affiche, puis l'enregistrement est refusé (« Choisissez un projet existant… », `TaskContentEditor.vue`, vers les lignes 101 à 105). Contraire à TASK 148 (PATCH n'accepte que `projectId`).
3. **Boutons Modifier et Supprimer affichés sur les commentaires de clôture**
   - Où : `frontend/src/components/task/TaskComments.vue` (`isAuthor`, vers la ligne 38, et vers les lignes 200 à 218) ; côté serveur, `Comments::assertAuthor()` refuse (`ClosingCommentImmutableException`, `src/Service/Comment/Comments.php`).
   - Le détail renvoie les commentaires de clôture (champ `sprintOccurrence` non nul, `CommentViewFactory`) ; l'interface ne regarde que l'auteur.
4. **Kanban : la carte bloquée reste dans sa colonne avec un simple badge**
   - Où : `frontend/src/views/KanbanView.vue` (vers les lignes 218 à 237). Sur le backlog (`BacklogView.vue`, vers les lignes 1119 à 1121) et la fiche (`TaskDetail.vue`, vers la ligne 95), le statut est bien remplacé par « Bloquée ».
   - Point d'interprétation : le blocage ne doit pas être une colonne (TASK 041), donc la carte reste dans la colonne de son statut. Il s'agit seulement de vérifier que la carte elle-même ne montre plus le statut (libellé, couleur) et met le blocage en avant. Consigner la règle retenue dans `Kanbai.md` §15 si elle change.

## Travail attendu

1. Point 1 : faire passer ces erreurs par `apiErrorLabel` (avec le titre de la tâche quand il est connu), message du serveur en repli.
2. Point 2 : ajouter à `ProjectAutocomplete` une option (par exemple `allowCreate`, vraie par défaut pour la création) ; à `false`, pas d'annonce de création, mais un message « Projet inconnu : choisissez un projet existant » dès la saisie.
3. Point 3 : masquer Modifier et Supprimer pour un commentaire de clôture. Mieux : le serveur expose `actions: {edit, delete}` par commentaire (comme `actions.delete` de la tâche, TASK 175), et l'interface s'y fie.
4. Point 4 : selon la règle retenue, rendre la carte bloquée visuellement distincte de son statut.

## DoD

- [ ] Tests Vitest : un refus `task_archived` au déblocage, au blocage et à l'assignation s'affiche en français.
- [ ] Test Vitest : l'éditeur de tâche n'annonce jamais de création de projet.
- [ ] Test Vitest (et fonctionnel si le serveur expose des actions) : pas de bouton Modifier ni Supprimer sur un commentaire de clôture de son propre auteur.
- [ ] Test Vitest du Kanban pour la carte bloquée, selon la règle retenue.
- [ ] `docs/api.md` à jour si un contrat change.
