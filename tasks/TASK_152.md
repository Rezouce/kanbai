# TASK 152 — Aligner les actions proposées sur les règles serveur

**Origine** : Kanbai.md :
- TASK 070 : « Les actions disponibles respectent le statut et les règles de modification » ;
- TASK 038 ;
- TASK 043 : « Le DoD, la description et les autres données de la tâche restent verrouillés selon les règles de sprint » ;
- décision TASK 117 : tâches Done d'un sprint clôturé verrouillées.

Audit du 2026-11-13.

**Priorité** : majeure. L'interface propose des actions que le serveur refuse ensuite en 409, et masque des actions autorisées.

**Dépend de** : TASK 147 (même fichier `TaskActions.php`, à faire avant ou par le même agent).

## Constat

`src/Service/Task/TaskActions.php:38-47` calcule les actions du détail de tâche :

```php
'edit' => !$archived && !$activeSprint,
'approve' => !$archived && $creator !== $actor && !$task->hasApprovalFrom($actor),
'withdrawApproval' => !$archived && $task->hasApprovalFrom($actor),
'changeTeam' => !$archived && !$activeSprint,
```

1. **Tâche Done d'un sprint clôturé**. `ClosedTaskLockRule` (`src/Domain/Task/ClosedTaskLockRule.php`) n'est pas prise en compte. L'interface affiche donc « Modifier », « Changer d'équipe », « Approuver » / « Retirer » et les contrôles de pièces jointes (`frontend/src/components/task/TaskDetail.vue:159, 185`). Le serveur refuse chacune de ces actions en 409 avec `TaskLockedAfterClosingException` :
   - `TaskEditing.php:137` ;
   - `TaskTeamChange.php:130` ;
   - `TaskApprovals.php:82-89` ;
   - `TaskAttachments.php:189`.
2. **Tâche bloquée hors sprint actif**. Le frontend masque « Modifier » dès que la tâche est bloquée (`TaskDetail.vue:203` : `detail.actions.edit && !detail.blocked`). Or le serveur autorise cette édition, ce qui est conforme à la DoD 043. À l'inverse, les pièces jointes directes de cette même tâche restent modifiables (`TaskDetail.vue:159, 185` ne testent pas `blocked`). Le comportement est donc incohérent.
3. **Règles recalculées côté client**. Le frontend ne lit aucune action pour les pièces jointes et recalcule ses propres règles localement.

## Travail attendu

1. Faire de `TaskActions` la seule source de vérité :
   - y appliquer `ClosedTaskLockRule` pour `edit`, `changeTeam`, `approve`, `withdrawApproval` et `delete` ;
   - ajouter une action `attachments` (ajout, suppression, remplacement de pièce jointe directe) calculée avec les mêmes règles que `TaskAttachments`.
2. Dans `TaskDetail.vue` :
   - supprimer les conditions locales (`!detail.blocked`) ;
   - n'utiliser que `detail.actions.*` ;
   - conditionner les contrôles de pièces jointes à `actions.attachments`.
3. Mettre à jour `docs/api.md` (objet `actions`) et le faux backend `frontend/src/testing/fakeTaskBackend.ts`.

## DoD

- [ ] Test fonctionnel : pour une tâche Done d'un sprint clôturé, `GET /api/tasks/{id}` renvoie `edit`, `changeTeam`, `approve`, `withdrawApproval` et `attachments` à false.
- [ ] Test fonctionnel : pour une tâche bloquée hors sprint actif, `edit` vaut true.
- [ ] Test Vitest : pour une tâche bloquée avec `actions.edit = true`, le bouton « Modifier » est visible.
- [ ] Test Vitest : les contrôles de pièces jointes suivent `actions.attachments`.
- [ ] Aucune règle de modification n'est recalculée dans `TaskDetail.vue`.
