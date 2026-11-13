# TASK 145 — Aligner le champ commentaire de clôture sur la règle serveur

**Origine** : Kanbai.md, TASK 053 (« Toute modification de story points à la clôture exige un commentaire »), et décision de la TASK 123. Audit du 2026-11-13.

**Priorité** : bloquante. Dans le cas courant, il est impossible de clôturer un sprint depuis l'interface.

**Dépend de** : aucune. À coordonner avec TASK 146, 175 et 178 (mêmes fichiers).

## Constat

Le serveur et le client ne définissent pas de la même façon une « modification » des story points.

**Côté serveur** (`src/Domain/Sprint/SprintClosingRule.php:54-71`), il y a modification dans deux cas :
- le total révisé (réalisés + restants) diffère du total initial ;
- à total égal, les réalisés diffèrent des prévus, ou les restants diffèrent de `initial − prévus`.

`SprintClosingPreparation.php:91-94` transmet bien les prévus de l'occurrence.

**Côté client** :
- `frontend/src/components/sprint/closingEntry.ts:51-58` (`storyPointsModified`) et `:61-71` (`commentRequired`) comparent seulement le total révisé au total initial. Ils ne reçoivent pas les prévus.
- `frontend/src/components/sprint/SprintClosingPreparation.vue:47-55` n'affiche la zone `closing-comment-<id>` que si cette règle client conclut à une modification. Sinon, `sentComment()` envoie `null`.

**Scénario qui échoue** :
1. Tâche non Done, 5 points prévus, total initial 5.
2. L'utilisateur saisit 3 réalisés et 2 restants.
3. Le client n'affiche pas de champ commentaire et envoie `comment: null`.
4. `POST /api/teams/{id}/active-sprint/closing-validation` répond `canClose: false` avec la violation `comment_required`.
5. `BacklogView.vue:699-702` affiche « Titre : comment_required », et l'utilisateur n'a aucun champ pour saisir le commentaire.

Même blocage pour une tâche Done planifiée partiellement : 3 prévus, total 5, saisie 5 réalisés et 0 restant.

## Travail attendu

1. Faire apparaître le champ commentaire chaque fois que le serveur l'exigera.
   - Solution recommandée, cohérente avec TASK 138 et la règle « une seule implémentation d'une règle » : afficher la zone commentaire dès que le serveur renvoie `storyPointsModified: true` pour la tâche. Ce champ figure déjà dans les items de `closing-validation`.
   - Autre solution : afficher la zone commentaire pour toutes les tâches.
   - À défaut : ajouter un paramètre `plannedStoryPoints` au miroir client et passer `item.plannedStoryPoints` depuis `SprintClosingPreparation.vue`.
2. Ne plus envoyer `comment: null` quand un commentaire a été saisi.
3. Afficher les violations du serveur avec un libellé français, et non leur code brut, au moins pour `comment_required` et les violations de story points (voir aussi TASK 171).

## DoD

- [ ] Test Vitest : 5 prévus / total 5, saisie 3 + 2 → le champ commentaire est visible ; une fois le commentaire saisi, la vérification aboutit.
- [ ] Test Vitest : tâche Done, 3 prévus / total 5, saisie 5 + 0 → le champ est visible.
- [ ] Le faux backend `frontend/src/testing/fakeSprintClosingBackend.ts` applique la même règle que `SprintClosingRule`, sinon les tests valideraient un comportement faux.
- [ ] Aucun code de violation brut n'est affiché à l'utilisateur.
