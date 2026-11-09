# TASK 115 — Corriger la réinitialisation des approvals quand titre et type changent ensemble

**Origine** : Kanbai.md, TASK 031 (règles de réinitialisation), 032 et 024 (type), règle transverse 20. Audit du 2026-11-09.

**Priorité** : haute (règle métier fausse).

**Dépend de** : aucune.

## Constat

- `src/Service/Task/TaskEditing.php:136-144` applique `reassignType()` **avant** `approvalReset->afterContentChange()`.
- `ReadyForWork.php:57` évalue alors l'état « prête » avec le nouveau type.
- Scénario A : tâche prête avec le type A (1 approval requis, 1 reçu) ; `PATCH {title, typeId: B}` où B exige 2 approvals. Après l'opération la tâche n'est plus prête, donc le reset n'a pas lieu alors que le titre a changé sur une tâche qui était prête.
- Scénario B : tâche non prête avec le type A (2 requis, 1 reçu) ; `PATCH {title, typeId: B}` où B exige 1. Le reset a lieu alors que la tâche n'était pas prête.
- Aucun test ne couvre la combinaison (`TaskEditingApprovalResetTest` teste séparément le contenu et le type).

## Travail attendu

1. Évaluer l'état « Ready for work » **avant** toute modification, puis appliquer les modifications, puis décider du reset.
2. Règle à appliquer : si le contenu (titre, description, DoD, story points) change et que la tâche était Ready for work avant l'opération (dans le backlog), les approvals sont réinitialisés, quel que soit le changement de type.
3. Si seul le type change : les approvals sont conservés et réévalués (TASK 031), sans reset.
4. Ne pas modifier le comportement pour les changements de projet et d'assignés.

## Définition de « terminé » (DoD)

- [ ] Scénario A : titre + type modifiés sur une tâche prête → approvals réinitialisés.
- [ ] Scénario B : titre + type modifiés sur une tâche non prête → approvals conservés (aucun reset).
- [ ] Type seul modifié → approvals conservés et tag Ready for work réévalué.
- [ ] Ces trois cas sont des tests Symfony (`TaskEditingApprovalResetTest`) et un test unitaire sur la logique de décision.
- [ ] `PROGRESS.md` ou le commentaire de `TaskEditing.php` décrit l'ordre d'évaluation.
