# TASK 100 — Démarrage du sprint (interface) et correction de la confirmation de capacité

**Origine** : Kanbai.md, TASK 048 (avertissement de capacité), 050 (démarrage du sprint), 051 (ajout de tâches à un sprint actif).

**Dépend de** : TASK 099.

## Constat

1. **Bug bloquant** : `frontend/src/api/sprints.ts:202-216` (`startSprint`) n'envoie jamais `confirmCapacityWarning`. Le backend le lit (`src/Controller/Api/SprintStartController.php:56`) et `src/Service/Sprint/SprintStart.php:77-79` refuse le démarrage tant qu'il n'est pas confirmé. Un sprint dont le total prévisionnel s'écarte de plus de 10 % ne peut donc jamais démarrer depuis l'interface, même après confirmation de l'utilisateur. La confirmation saisie dans `SprintPreparation.vue:78-87` est perdue.
2. **Pas de bouton de démarrage** : aucun appelant de `startSprint` dans l'interface.
3. **Pas d'ajout en cours de sprint** : `addTaskToActiveSprint` (`sprints.ts:241`) n'a aucun appelant.

## Travail attendu

1. Ajouter le paramètre `confirmCapacityWarning` à `startSprint` et le transmettre depuis l'écran de démarrage, en plus de `confirmMissingStoryPoints`.
2. Afficher l'avertissement de capacité (écart relatif > 10 % par rapport à la moyenne des quatre derniers sprints clôturés) avec une confirmation explicite ; si la moyenne est nulle, ne rien afficher.
3. Bouton « Démarrer le sprint » en fin de préparation. Le nom est généré côté serveur et affiché en lecture seule.
4. Dans un sprint actif : action « Ajouter une tâche » depuis le backlog, pour les tâches Ready for work et non bloquées, marquées Not planned. Les règles type/équipe sont revérifiées côté serveur.

## Définition de « terminé » (DoD)

- [ ] Le démarrage depuis l'interface aboutit quand l'utilisateur a confirmé l'avertissement de capacité (test de bout en bout).
- [ ] L'avertissement n'apparaît que si l'écart est strictement supérieur à 10 %, et jamais si la moyenne est nulle.
- [ ] Le démarrage est manuel ; le nom `Sprint X - Nom de l'équipe` est affiché, non modifiable.
- [ ] Une équipe ne peut avoir qu'un sprint actif (le bouton est désactivé ou un message explique le blocage).
- [ ] Une tâche peut être ajoutée à un sprint actif depuis l'interface si elle est Ready for work et non bloquée ; elle est marquée Not planned.
- [ ] Tests Vitest sur la confirmation et test fonctionnel du démarrage avec avertissement confirmé.
