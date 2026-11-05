# TASK 091 — Interface de suppression et d'archivage, historique du commentaire d'archivage

**Origine** : Kanbai.md, TASK 034 (suppression des tâches), TASK 056 (historique des tâches), TASK 071 (confirmations).

**Dépend de** : TASK 106 (détail de tâche).

## Constat

- Le backend applique les règles (Done jamais supprimable, sprint actif refusé, archivage avec commentaire si la tâche a participé à un sprint, suppression physique sinon) : `src/Controller/Api/TaskDeletionController.php:40`.
- Dans l'interface, `frontend/src/components/task/TaskDetail.vue:128` émet `delete` sans dialogue et sans commentaire obligatoire. Aucun appel `DELETE /api/tasks/{id}` n'existe.
- Le commentaire d'archivage est stocké (`src/Entity/Task.php:505-514`) mais n'apparaît que dans la vue d'occurrence de sprint (`src/Service/Sprint/SprintOccurrenceViewFactory.php:51-56`). Il n'est pas dans l'historique de la tâche : `src/Service/Task/TaskHistory.php` ne le référence pas. Or la spec demande qu'il soit conservé dans l'historique de la tâche (TASK 034 DoD).

## Travail attendu

1. Backend : ajouter à `TaskHistory` une entrée d'archivage (auteur, date, commentaire de suppression), exposée dans l'API de détail.
2. Interface : action « Supprimer » ou « Archiver » selon les règles. Le dialogue indique la conséquence (archivage définitif, non restaurable, ou suppression physique) et exige le commentaire quand il est requis.
3. Les actions sont masquées pour les tâches Done ou en sprint actif, et refusées côté backend si l'interface est contournée.

## Définition de « terminé » (DoD)

- [ ] Une tâche Done ne peut pas être supprimée depuis l'interface.
- [ ] Une tâche en sprint actif ne peut pas être supprimée.
- [ ] Une tâche ayant participé à un sprint est archivée avec un commentaire obligatoire.
- [ ] Une tâche jamais entrée dans un sprint est supprimée physiquement après confirmation.
- [ ] Le commentaire d'archivage apparaît dans l'historique de la tâche.
- [ ] Une tâche archivée n'apparaît plus dans les backlogs ni les Kanban.
- [ ] Tests Vitest sur le dialogue et tests fonctionnels sur l'historique.
