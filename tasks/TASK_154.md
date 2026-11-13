# TASK 154 — Verrouiller les écritures de pièces jointes et de commentaires

**Origine** :
- Kanbai.md TASK 075 : « Les règles métier sont revérifiées au moment de l'écriture » et « Les opérations critiques utilisent des transactions ou un mécanisme équivalent ».
- Kanbai.md TASK 029 et TASK 031 : pièces jointes et réinitialisation des approvals.
- Règle §14-18.
- Point ouvert de la TASK 125 (`McpCommentAddition` sans verrou).

Audit du 2026-11-13.

**Priorité** : majeure.

**Dépend de** : aucune.

## Constat

### Pièces jointes directes

Les autres services d'écriture sur une tâche (`TaskEditing`, `TaskDeletion`, `TaskTeamChange`, `TaskStatusTransition`, `TaskBlocking`) verrouillent la ligne d'équipe, puis la tâche, avant de la rafraîchir et de revérifier les règles.

`src/Service/Attachment/TaskAttachments.php` ne le fait pas :
- `add` (l. 55) et `delete` (l. 74) n'ouvrent ni transaction ni verrou ;
- `replace` (l. 142) ouvre une transaction, mais sans verrou d'équipe ni de tâche ;
- les contrôles « archivée », « sprint actif », « verrouillée après clôture » et « Ready » portent sur l'entité lue en début de requête.

Scénarios :
1. Un sprint démarre, ou la tâche est archivée, entre la lecture et l'écriture : une pièce jointe est ajoutée, supprimée ou remplacée sur une tâche déjà verrouillée.
2. Une approbation est validée en même temps qu'une suppression de pièce jointe. `ApprovalReset` ne vide que la collection chargée, donc l'approbation concurrente survit. Une tâche Ready modifiée garde alors un approval qu'elle aurait dû perdre.

### Commentaires via MCP

- `src/Service/Comment/McpCommentAddition.php:39-45` vérifie `isArchived()` hors verrou.
- `Comments::addWithFiles` ne verrouille pas la tâche.
- Si la tâche est supprimée en parallèle, la violation de clé étrangère n'est pas convertie : `CommentAdditionTool.php:62` renvoie l'erreur JSON-RPC générique « Error while executing tool » au lieu de « Task not found. ».

## Travail attendu

1. Dans `TaskAttachments::add/delete/replace`, reprendre le schéma des autres services :
   - transaction DBAL explicite (pas `wrapInTransaction()`, qui ferme l'EntityManager sur une exception métier, cf. commentaire de `TaskBlocking.php:54`) ;
   - verrou d'équipe puis verrou de tâche (`refresh` avec `PESSIMISTIC_WRITE`) ;
   - revérification des règles sous verrou.
2. Faire la réinitialisation des approvals sous ce verrou, pour qu'une approbation concurrente soit sérialisée.
3. Appliquer le même verrou à l'ajout de commentaire, au moins dans le chemin MCP, et revérifier l'archivage sous verrou.
4. Traduire une tâche disparue en `TaskNotFoundException`, convertie en « Task not found. » par l'outil.
5. Respecter l'ordre des verrous documenté dans `PROGRESS.md`, section « Conventions » : équipes par id croissant, puis tâche, puis types.

## DoD

- [ ] Test de concurrence réelle (modèle : `tests/Functional/Concurrency/RealConcurrentRequestsTest.php`) : suppression de pièce jointe et approbation simultanées sur une tâche Ready. À la fin, l'état est cohérent : soit l'approbation est postérieure à la réinitialisation, soit elle est effacée.
- [ ] Test : un ajout de pièce jointe après le démarrage du sprint, avec une entité lue avant ce démarrage, est refusé en 409.
- [ ] Test MCP : `add_comment` sur une tâche supprimée renvoie « Task not found. ».
