# TASK 192 — Avertissement de capacité : seuil exact et confirmation explicite

**Origine** : Kanbai.md TASK 048 (« L'avertissement apparaît uniquement si l'écart est strictement supérieur à 10 % », « L'utilisateur doit confirmer pour continuer malgré l'avertissement »), TASK 071 (avertissement de capacité). Décision §15 TASK 178 (comparaison des story points avec tolérance). Audit de conformité du 2026-11-17.

**Priorité** : mineure.

**Dépend de** : aucune.

## Constat

1. **Un écart d'exactement 10 % déclenche l'avertissement**
   - Où : `src/Domain/Sprint/CapacityDeviation.php`, `relative()` (vers la ligne 20) et `isWarning()` (vers la ligne 40).
   - `abs($planned - $average) / $average > 0.1` est calculé en flottants sans tolérance, alors que TASK 178 impose `StoryPoints::equals()` (écart < 1e-9) pour les valeurs calculées.
   - Exemple : moyenne 8, prévision 8,8. `8.8 - 8` vaut `0.8000000000000007`, divisé par 8 : `0.10000000000000009 > 0.1`. Même résultat avec une moyenne de 1 et une prévision de 1,1.
   - Conséquence : le serveur exige `confirmCapacityWarning` au démarrage (`src/Service/Sprint/SprintStart.php`, vers la ligne 104) et l'interface affiche « écart 10 % » comme supérieur au seuil de 10 %.
2. **La confirmation de l'avertissement est posée sans action de l'utilisateur**
   - Où : `frontend/src/views/BacklogView.vue` (vers la ligne 718) : `sprintCapacityConfirmed.value = validation.capacity.warning`.
   - Scénario : à la préparation, le total inclut une tâche à story points obligatoires sans estimation, donc sans avertissement. À la validation, cette tâche est exclue (TASK 163) et le total retenu dépasse le seuil. Le frontend envoie `confirmCapacityWarning: true` alors que l'utilisateur n'a rien coché ; seule la boîte générique « Démarrer le sprint » cite l'écart parmi ses conséquences.
3. **La case de confirmation de la préparation n'est jamais décochée**
   - Où : `frontend/src/components/sprint/SprintPreparation.vue` (`capacityConfirmed`, vers les lignes 47 et 85).
   - Scénario : l'utilisateur coche « Continuer quand même » pour un écart de 12 %, puis modifie les valeurs : l'écart passe à 80 %, la case reste cochée et vaut confirmation.

## Travail attendu

1. Point 1 : comparer avec tolérance (écart strictement supérieur à `0.1 + 1e-9`, ou arrondi cohérent avec `StoryPoints`), dans `CapacityDeviation` uniquement (règle centralisée, pas de copie côté frontend, TASK 175).
2. Points 2 et 3 : la confirmation porte sur l'écart affiché.
   - À l'étape de validation, si le serveur signale un avertissement que l'utilisateur n'a pas confirmé pour ces valeurs, afficher l'écart et une case de confirmation propre, décochée.
   - Décocher la case de la préparation dès que le total prévisionnel (donc l'écart renvoyé par `sprint-preparation`) change.

## DoD

- [ ] Test unitaire `CapacityDeviation` : moyenne 8 / prévision 8,8 et moyenne 1 / prévision 1,1 ne déclenchent pas l'avertissement ; 8,81 le déclenche.
- [ ] Test fonctionnel : démarrage d'un sprint à exactement 10 % d'écart sans `confirmCapacityWarning` → accepté.
- [ ] Test Vitest (`BacklogView` monté avec le faux backend) : un avertissement apparu seulement à la validation exige que l'utilisateur coche une case avant de démarrer ; aucun POST ne part avec `confirmCapacityWarning: true` sans action.
- [ ] Test Vitest : la case de la préparation se décoche quand l'écart change.
