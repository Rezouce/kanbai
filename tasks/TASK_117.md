# TASK 117 — Verrouiller les tâches Done d'un sprint clôturé

**Origine** : Kanbai.md, TASK 040 (Done d'un sprint clôturé non réouvrable), 034, 031, 032, 066 (« une tâche déjà clôturée et définitive ne peut pas être réouverte ou modifiée »), règle transverse 12. Audit du 2026-11-09.

**Priorité** : haute.

**Dépend de** : TASK 115 (même service d'édition).

## Constat

- Les gardes `TaskEditing.php:120`, `TaskTeamChange.php:123` et `TaskAttachments.php:119` ne vérifient que le sprint **actif**.
- Une tâche Done d'un sprint clôturé peut donc recevoir `PATCH /api/tasks/{id}` (titre) ou `POST /api/tasks/{id}/team` : la requête semble acceptée (lecture du code, non rejouée).
- Kanbai.md:1426 dit « une tâche déjà clôturée et définitive ne peut pas être réouverte ou modifiée ». Kanbai.md:1175 parle de l'historique, qui doit rester intact.

## Travail attendu

1. Définir une règle unique dans le domaine (`src/Domain/Task`) : une tâche dont le statut est Done et qui a participé à un sprint clôturé est **figée** pour titre, description, DoD, story points, équipe, type, pièces jointes et approvals.
2. Les autres gardes (archivage, sprint actif, blocage) restent inchangées.
3. Les assignations et commentaires restent autorisés : la spec ne les interdit pas (TASK 030).
4. Appliquer la règle dans `TaskEditing`, `TaskTeamChange`, `TaskAttachments`, `ApprovalReset`, `TaskApprovals` et les outils MCP correspondants.
5. Réponse : 409 avec un code explicite (`task_locked_after_closing`).

## Définition de « terminé » (DoD)

- [ ] `PATCH` du titre d'une tâche Done d'un sprint clôturé renvoie 409 (test Symfony).
- [ ] `POST /team` sur la même tâche renvoie 409 (test Symfony).
- [ ] Ajout ou suppression de pièce jointe sur la même tâche renvoie 409 (test Symfony).
- [ ] Approve et retrait d'approval sur la même tâche renvoient 409 (test Symfony).
- [ ] Une tâche non Done d'un sprint clôturé reste modifiable (test de non-régression).
- [ ] Les données du sprint clôturé ne sont pas modifiées par ces tentatives (test).
- [ ] La règle est documentée dans `docs/api.md` et `Kanbai.md` §14 n'est pas contredit.
