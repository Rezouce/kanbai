# TASK 118 — Définir et appliquer les écritures autorisées sur une tâche archivée

**Origine** : Kanbai.md, TASK 034 (une tâche archivée n'apparaît plus dans les backlogs ni les Kanban, ne peut pas être restaurée), 030 (commentaires à tout moment). Audit du 2026-11-09.

**Priorité** : moyenne.

**Dépend de** : aucune.

## Constat

- Une tâche archivée refuse modifications (`TaskEditing.php:115`), approbations (`TaskApprovals.php:68`) et changement d'équipe.
- Elle accepte en revanche les assignations (`TaskAssignments.php:20`), les commentaires (`Comments.php:25`), l'ajout et la suppression de pièces jointes (`TaskAttachments.php:47-75`, sans contrôle d'archivage).
- La spec ne dit pas explicitement quelles écritures sont interdites sur une tâche archivée : la règle est donc incohérente, pas forcément fausse.

## Travail attendu

1. Décider de la règle, et la documenter dans `docs/api.md` : par défaut, une tâche archivée est **en lecture seule**, sauf les commentaires (TASK 030 : « à tout moment »).
2. Appliquer la règle à `TaskAssignments`, `TaskAttachments` et aux outils MCP correspondants.
3. Réponse : 409 avec code `task_archived`.

## Définition de « terminé » (DoD)

- [ ] Assignation, retrait d'assigné, ajout et suppression de pièce jointe sur une tâche archivée renvoient 409 (tests Symfony).
- [ ] Un commentaire sur une tâche archivée reste possible (test de non-régression).
- [ ] Les outils MCP ont le même comportement que l'API (test MCP).
- [ ] La règle est documentée dans `docs/api.md`.
