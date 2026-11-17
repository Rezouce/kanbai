# TASK 185 — Démarrage et ajout au sprint : suivre le verdict du serveur et empêcher le double envoi

**Origine** : Kanbai.md TASK 046, 049 (« Les règles sont revérifiées au moment réel du démarrage »), 050 (un seul sprint actif par équipe), 051 (ajout au sprint actif). Audit complémentaire TASK 182 du 2026-11-17.

**Priorité** : mineure.

**Dépend de** : aucune.

## Constat

1. **Bouton « Démarrer » actif alors que le serveur refusera**
   - Où : `frontend/src/components/sprint/SprintStartValidation.vue` (vers les lignes 46 à 50) et `BacklogView.vue` (vers la ligne 917).
   - `BacklogView` ne transmet que `entry.violation`. Le champ `plannedViolation` (`negative`, `missing`, `exceeds_estimate`) renvoyé par `POST /api/teams/{id}/sprint-start-validation` n'est ni transmis ni affiché.
   - Côté serveur, `SprintStartValidationResult::canStart()` est faux dès qu'une tâche retenue a une valeur prévue invalide.
   - Exemple : un autre utilisateur baisse l'estimation entre la préparation et la validation. L'interface propose quand même « Démarrer le sprint », et le refus du serveur s'affiche en anglais.
2. **Démarrage sans garde « en cours »**
   - Où : `SprintStartValidation.vue` (vers la ligne 116, `:action="() => emit('start', confirmed)"`) et `BacklogView.vue` (vers les lignes 692 à 709).
   - L'action rend la main tout de suite. La boîte de confirmation se ferme avant la réponse et son état `pending` ne sert à rien.
   - Le déclencheur reste actif pendant la requête : un second POST peut partir.
   - L'erreur s'affiche dans `sprintError`, hors de la boîte.
3. **Ajout au sprint actif sans garde**
   - Où : `BacklogView.vue`, `addToSprint` (vers les lignes 90 à 105).
   - Un double clic envoie deux POST. Le second répond 422 « déjà dans le sprint », et ce message s'affiche à côté du message de succès.

## Travail attendu

- Point 1 : transmettre et afficher `plannedViolation` par tâche, et conditionner le bouton au `canStart` du serveur, combiné à la case de confirmation.
- Point 2 : passer à `ConfirmedAction` une fonction qui renvoie la promesse du démarrage, et désactiver le bouton pendant l'appel.
- Point 3 : ajouter un état « en cours » par tâche, avec le bouton désactivé pendant l'appel.

## DoD

- [ ] Tests Vitest qui montent `BacklogView` avec le faux backend :
  - `plannedViolation` est affiché et le bouton est désactivé quand le serveur répond `canStart: false` ;
  - un seul POST part sur un double clic, au démarrage comme à l'ajout au sprint.
- [ ] Le faux backend renvoie `canStart` et `plannedViolation` comme le vrai.
