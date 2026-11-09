# TASK 121 — Refuser une borne de sélection qui n'est pas Ready for work

**Origine** : Kanbai.md, TASK 045 (sélection des tâches d'un sprint), DoD « le clic sélectionne la tâche choisie et les tâches éligibles précédentes ». Audit du 2026-11-09.

**Priorité** : moyenne.

**Dépend de** : aucune.

## Constat

- Avec le backlog `1R 2R 3R 4N 5R`, `POST` sélection avec `boundTaskId = 5` renvoie 200 et `[1,2,3]` : la tâche 5 choisie n'est pas sélectionnée et aucune erreur n'est levée.
- `src/Domain/Sprint/SprintSelectionBound.php:21-38` ignore silencieusement une borne non Ready.
- `tests/Unit/Sprint/SprintSelectionBoundTest.php:35-38` fige ce comportement.

## Travail attendu

1. Décider : une borne non Ready est refusée (recommandé, car la DoD dit que le clic sélectionne la tâche choisie).
2. Lever une exception de domaine `InvalidSprintSelectionBoundException` (existe déjà) avec un message explicite, et renvoyer 422.
3. Mettre à jour le test unitaire pour attendre l'exception.
4. Côté frontend, `SprintTaskSelection.vue` doit afficher le message et ne pas tenter de sélection.
5. Si la borne est une tâche Done ou archivée : même refus.

## Définition de « terminé » (DoD)

- [ ] Borne sur une tâche non Ready → 422 avec message explicite (test Symfony et test unitaire).
- [ ] Borne sur une tâche Done ou archivée → 422 (test).
- [ ] Borne sur une tâche Ready → comportement inchangé (non-régression).
- [ ] L'interface affiche l'erreur (test Vitest).
- [ ] `docs/api.md` documente le refus.
