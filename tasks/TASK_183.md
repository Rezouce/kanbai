# TASK 183 — API : corriger les erreurs mal converties

**Origine** : Kanbai.md TASK 077 (« Les erreurs possibles sont documentées »), §14 (réponses JSON). Audit complémentaire TASK 182 du 2026-11-17.

**Priorité** : majeure (des cas documentés en 404 ou 409 répondent 500).

**Dépend de** : aucune.

## Constat

La doc `docs/api.md` a été corrigée en TASK 182 partout où le code était juste. Les écarts suivants viennent du code.

1. **500 au lieu de 404 sur les pièces jointes**
   - Routes : `POST /api/tasks/{id}/attachments`, `DELETE /api/attachments/{id}`, `POST /api/attachments/{id}/replace`.
   - Cas : la tâche est supprimée pendant que la requête attend son verrou. La doc promet un 404 `{"error": "Task not found."}`.
   - Cause : `src/Controller/Api/AttachmentController.php` contient trois `catch (TaskNotFoundException)` (vers les lignes 86, 136 et 174), mais le fichier n'importe pas `App\Domain\Task\Exception\TaskNotFoundException`. Le nom se résout donc en `App\Controller\Api\TaskNotFoundException`, une classe qui n'existe pas, et le catch ne correspond jamais.
   - Effet : l'exception levée par `TaskAttachments::locked()` (via `TaskRepository::lockById()`) remonte en 500.
2. **500 au lieu de 404 sur l'approbation et les commentaires**
   - Routes : `POST /api/tasks/{id}/approval` et `POST /api/tasks/{id}/comments`, quand la tâche est supprimée en concurrence.
   - Approbation : `TaskApprovals` verrouille avec `EntityManager::refresh($task, PESSIMISTIC_WRITE)`, qui ne signale pas une ligne disparue. L'insertion échoue ensuite sur la clé étrangère `approval.task_id`.
   - Commentaires : `Comments::add()` ne prend aucun verrou.
   - La doc (Conventions, « Conflicts and concurrent writes ») promet un 404.
3. **Code `task_archived` absent**
   - Routes : `PATCH /api/tasks/{id}` (`TaskController`), `POST /api/tasks/{id}/team` (`TaskTeamController`), `POST` et `DELETE /api/tasks/{id}/approval` (`TaskApprovalController`).
   - Ces routes répondent 409 `{"error"}` pour une tâche archivée, sans `"code": "task_archived"`. La section « Archived tasks (read only) » de la doc promet ce code, que les assignations, le statut, le déblocage et les pièces jointes renvoient déjà.
4. **Erreurs du framework rendues en HTML**
   - Routes : `POST /api/invitations` (`InvitationController`), `POST /api/password-resets` et `POST /api/password-resets/{token}` (`PasswordResetController`).
   - Ces routes n'ont pas `format: 'json'`. Le 422 de `#[MapRequestPayload]` est donc rendu selon l'en-tête `Accept`, et sans `Accept: application/json` le client reçoit une page HTML.
   - Les tests ne le voient pas : `jsonRequest()` envoie `Accept: application/json`.
5. **`#[MapQueryString]` répond 404 au lieu de 422**
   - Routes : `GET /api/teams`, `GET /api/projects`, `GET /api/teams/{id}/backlog`.
   - Une valeur invalide (`includeArchived=foo`, `includeDone=maybe`) répond 404. C'est la valeur par défaut de `validationFailedStatusCode` dans Symfony. Le client ne peut pas distinguer ce cas d'une équipe inconnue.
   - La doc décrit aujourd'hui ce 404 et renvoie à cette tâche.
6. **Observation, à traiter si c'est simple** : après plusieurs déplacements d'équipe concurrents successifs, `TaskTeamChange::move()` et `BacklogReordering` lèvent une `\RuntimeException`, donc un 500.

## Travail attendu

- Corriger chaque point. Pistes :
  - point 1 : ajouter l'import manquant ;
  - point 2 : verrouiller par `TaskRepository::lockById()`, comme le font `TaskAssignments` et `TaskStatusTransition`, et convertir l'exception en 404 ;
  - point 3 : ajouter `'code' => ArchivedTaskException::CODE` ;
  - point 4 : ajouter `format: 'json'` sur les routes ;
  - point 5 : `#[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]`.
- Mettre à jour `docs/api.md` :
  - le paragraphe « Notes on the 422 body » (point 5) ;
  - les routes concernées.

## DoD

- [ ] Un test fonctionnel par point. Il échouait avant la correction :
  - points 1 et 2 : suppression concurrente simulée, sur le modèle de `tests/Functional/Concurrency` ;
  - point 3 : corps 409 avec `code` ;
  - point 4 : 422 en JSON sans en-tête `Accept` ;
  - point 5 : 422 sur un booléen de requête invalide.
- [ ] `docs/api.md` décrit le comportement final.
