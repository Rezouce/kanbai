# TASK 159 — Décider du report des story points restants après clôture

**Origine** :
- Kanbai.md TASK 046 (« Valeur initiale : story points totaux estimés de la tâche »).
- TASK 052 (« story points restants révisés »).
- TASK 054 (« Les tâches non Done peuvent être sélectionnées dans un sprint ultérieur »).

Audit du 2026-11-13.

**Priorité** : majeure si le report est attendu ; sinon, simple décision à consigner.

**Dépend de** : décision produit.

## Constat

La clôture écrit seulement l'occurrence de sprint (`src/Service/Sprint/SprintClosingRecording.php:55-68`, `src/Entity/SprintOccurrence.php:87`). Elle ne touche pas aux story points estimés de la tâche.

Exemple :
1. Une tâche estimée à 8 points est clôturée avec 5 réalisés et 3 restants.
2. Au sprint suivant, la prévision est préremplie à 8 et plafonnée à 8 (`src/Service/Sprint/SprintPreparation.php:51-52`).
3. Le total initial de la nouvelle occurrence vaut aussi 8.

Pour aligner l'estimation, il faut éditer la tâche. Or cette édition réinitialise les approvals d'une tâche Ready (`src/Service/Task/TaskEditing.php:104-107, 161-163`). La tâche n'est alors plus sélectionnable avant une nouvelle approbation.

La spec ne tranche pas ce point.

## Décision à prendre

- **(a) Report** : à la clôture, pour une tâche non Done, les story points estimés de la tâche prennent la valeur des restants révisés. Cette mise à jour automatique ne réinitialise pas les approvals, car ce n'est pas une modification de contenu par un développeur.
- **(b) Pas de report** : on conserve le comportement actuel et on documente que l'estimation doit être révisée à la main.

Par défaut : (a). C'est le sens usuel de « restants révisés » ; cela évite qu'une tâche approuvée perde ses approvals entre deux sprints.

Consigner la décision dans `Kanbai.md` §15.

## Travail attendu (si (a))

1. Dans `SprintClosingRecording` (ou `SprintClosing`), pour chaque tâche non Done, affecter les restants révisés aux story points de la tâche, dans la même transaction, sans passer par `ApprovalReset`.
2. Ne pas modifier les valeurs figées des occurrences : total initial et prévus.
3. Mettre à jour `docs/api.md` et l'historique si nécessaire.

## DoD

- [ ] Test fonctionnel : une tâche de 8 points est clôturée avec 5 réalisés et 3 restants. Ensuite, la tâche vaut 3 points, ses approvals sont intacts, et la préparation du sprint suivant préremplit 3.
- [ ] Test : l'occurrence du sprint clos garde un total initial de 8.
- [ ] La décision est consignée dans `Kanbai.md` §15.
