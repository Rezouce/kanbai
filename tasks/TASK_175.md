# TASK 175 — Supprimer les doublons de règles métier côté frontend

**Origine** : Kanbai.md TASK 072 (« Les validations ne dépendent pas uniquement du frontend ») et §13 (« Aucun agent ne doit créer une seconde implémentation d'une règle métier déjà centralisée »). Décision TASK 138. Point ouvert de la TASK 119 (`fakeTaskBackend.ts` non aligné). Audit du 2026-11-13.

**Priorité** : mineure. Le risque n'est pas seulement visuel : la divergence de `closingEntry.ts` est la cause du bloquant traité en TASK 145.

**Dépend de** : TASK 145 et 178, qui touchent `closingEntry.ts`. Les faire avant ou par le même agent.

## Constat

### Copies client de règles serveur encore utilisées par les vues

- `frontend/src/components/sprint/plannedStoryPoints.ts` : `checkPlanned` copie `PlannedStoryPoints`. Utilisé par `SprintPreparation.vue:37`.
- `frontend/src/components/sprint/selectionBound.ts` : `selectUpTo` copie `SprintSelectionBound`. Utilisé par `SprintTaskSelection.vue:26`.
- `frontend/src/components/sprint/closingEntry.ts` : `closingViolations` et `storyPointsModified` copient `SprintClosingRule`. Utilisés par `SprintClosingPreparation.vue:48, 61`. Ces copies ont déjà divergé (TASK 145).
- Règle « archiver si la tâche a participé à un sprint, sinon supprimer » : recalculée dans `TaskDetail.vue:39` et `TaskDetailView.vue:196` au lieu d'utiliser la décision de `TaskDeletionRule`.

### Faux backend des tests non aligné

`frontend/src/testing/fakeTaskBackend.ts:104-108` (`statusTargetsOf`) propose des transitions hors sprint actif pour une tâche non Done. Or `TaskActions` et `TaskStatusTransition::targetsFrom()` (`src/Service/Task/TaskStatusTransition.php:115-119`) n'en proposent aucune (décision TASK 119). Les tests Vitest peuvent donc valider un comportement que le vrai backend refuse.

## Travail attendu

1. Pour chaque copie, s'appuyer sur la réponse du serveur, qui existe déjà :
   - préparation : `POST /api/teams/{id}/sprint-preparation` renvoie `violation` par item ;
   - sélection : `POST /api/teams/{id}/sprint-selection` renvoie la sélection ;
   - clôture : `closing-validation` renvoie `violations` et `storyPointsModified`.

   Garder éventuellement un pré-contrôle client limité au format (nombre ≥ 0), sans règle métier.
2. Pour la suppression ou l'archivage, exposer dans `actions` du détail le résultat de `TaskDeletionRule` (par exemple `delete: "archive" | "delete" | false`) et l'utiliser dans le frontend.
3. Aligner `fakeTaskBackend.ts` sur `TaskStatusTransition` : aucune cible hors sprint actif.
4. Supprimer les modules devenus inutiles et leurs specs.

## DoD

- [ ] `plannedStoryPoints.ts`, `selectionBound.ts` et la partie règle de `closingEntry.ts` sont supprimés, ou réduits à des contrôles de format.
- [ ] Les vues affichent les violations renvoyées par le serveur. Vérifié par des tests Vitest avec des faux backends alignés sur les règles PHP.
- [ ] `fakeTaskBackend.ts` ne propose aucune transition hors sprint actif.
- [ ] `TaskDetail` ne recalcule plus la règle d'archivage.
