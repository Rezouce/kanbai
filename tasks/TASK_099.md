# TASK 099 — Sélection d'équipe, sélection des tâches et préparation du sprint (interface)

**Origine** : Kanbai.md, TASK 044 (sélection de l'équipe), 045 (sélection des tâches par borne), 046 (préparation), 049 (validations avant démarrage).

**Dépend de** : TASK 079, TASK 092 (backlog complet), TASK 094.

## Constat

- Le backend est conforme : `GET /api/sprints/team-options`, `POST /api/teams/{id}/sprint-selection`, `POST /api/teams/{id}/sprint-preparation`.
- Les composants `frontend/src/components/sprint/SprintTeamSelect.vue`, `SprintTaskSelection.vue`, `SprintPreparation.vue`, `SprintStartValidation.vue` sont corrects mais non montés. `fetchSprintTeamOptions` n'a aucun appelant. Aucun écran backlog n'appelle la sélection.

## Travail attendu

1. Bouton « Démarrer un sprint » accessible depuis le backlog. Il ouvre le dropdown d'équipes (équipes actives, celles du développeur en tête, aucune présélection).
2. Sur le backlog complet et sans filtre, un clic sur une tâche définit la borne ; les tâches éligibles précédentes sont sélectionnées jusqu'à la première non Ready for work (règle de `SprintSelectionBound`). Les Done sont exclues.
3. Étape de préparation : story points prévisionnels par tâche (préremplis avec le total estimé, ne dépassant pas le total), total prévisionnel affiché. Retour possible à la sélection en conservant les valeurs saisies.
4. Avant de passer au démarrage, afficher les validations de TASK 049 (tâches sans story points autorisées ou exclues, confirmation).

## Définition de « terminé » (DoD)

- [ ] Le dropdown propose toutes les équipes actives, celles du développeur en premier, sans présélection.
- [ ] Un clic sur une tâche sélectionne les tâches éligibles précédentes jusqu'à la première non Ready for work.
- [ ] Les tâches Done sont exclues.
- [ ] Au moins une tâche doit être sélectionnée pour continuer.
- [ ] Les story points prévisionnels sont préremplis, ne peuvent pas dépasser le total estimé, et les valeurs saisies sont conservées au retour.
- [ ] L'utilisateur est averti des tâches sans story points et doit confirmer.
- [ ] Tests Vitest sur la sélection et tests fonctionnels sur la borne.
