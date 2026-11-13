# TASK 148 — Changer le projet et le type d'une tâche depuis l'interface

**Origine** : Kanbai.md TASK 031 :
- « Un changement de projet conserve les approvals » ;
- « Un changement de type conserve les approvals et les réévalue ».

Voir aussi la TASK 006. Audit du 2026-11-13.

**Priorité** : majeure, car une fonctionnalité spécifiée est inaccessible depuis l'interface.

**Dépend de** : aucune. À coordonner avec la TASK 153, qui touche le même composant d'édition.

## Constat

- Le backend gère ces changements. `PATCH /api/tasks/{id}` accepte `projectId` et `typeId` (`src/Dto/TaskUpdateRequest.php:34-36`, `src/Service/Task/TaskEditing.php`, vers les lignes 105 et 155-160).
  - Les approvals sont conservés puis réévalués.
  - Le changement est refusé si la tâche est dans un sprint actif.
- Le frontend n'envoie jamais ces champs :
  - `TaskPatch` (`frontend/src/api/tasks.ts:66-71`) ne contient que `title`, `description`, `dod` et `storyPoints` ;
  - `TaskContentEditor.vue:33-38` n'envoie que ces quatre champs ;
  - hors création, `typeId` n'est envoyé qu'au changement d'équipe (`changeTaskTeam`).
- Résultat : une tâche du backlog ne peut changer ni de projet, ni de type au sein de la même équipe.

## Travail attendu

1. Ajouter `projectId` et `typeId` à `TaskPatch`.
2. Dans l'édition d'une tâche (`TaskContentEditor.vue`, ou un contrôle dédié dans `TaskDetail.vue`) :
   - **Projet** : choix via `ProjectAutocomplete`, parmi les projets actifs existants. Vérifier si le PATCH doit aussi accepter un nouveau nom, comme `projectName` à la création. Sinon, limiter le choix aux projets existants et le documenter.
   - **Type** : choix parmi les types associés à l'équipe de la tâche, via `fetchTeamTaskTypes(teamId)` (`GET /api/teams/{teamId}/task-types`).
3. N'envoyer que les champs réellement modifiés. Un PATCH qui renvoie tous les champs écrase les modifications concurrentes (voir TASK 153).
4. Afficher clairement les refus du serveur : sprint actif, type non associé, projet archivé.

## DoD

- [ ] Test Vitest : changer le projet, puis le type, d'une tâche du backlog envoie un `PATCH` contenant seulement `projectId` ou `typeId`, et l'affichage est mis à jour.
- [ ] Test fonctionnel (existant ou à compléter) : sur une tâche Ready, un changement de projet ou de type conserve les approvals, et Ready est réévalué selon les règles du nouveau couple type/équipe.
- [ ] Les contrôles sont absents ou désactivés quand `actions.edit` vaut false.
