# TASK 163 — Démarrage de sprint : exclure au lieu de bloquer

**Origine** : Kanbai.md TASK 049 :
- « Si les story points sont obligatoires, une tâche sans valeur doit être exclue du démarrage » ;
- « Les tâches non autorisées ne peuvent pas être ajoutées malgré une confirmation ».

Audit du 2026-11-13.

**Priorité** : mineure, interprétation à trancher.

**Dépend de** : décision produit.

## Constat

Une tâche Ready sans story points, alors que son couple type/équipe les rend obligatoires, bloque tout le démarrage du sprint :
- `canStart` vaut false (`src/Service/Sprint/SprintStartValidationResult.php:39-47`) ;
- le démarrage est refusé (`src/Service/Sprint/SprintStart.php:66-73`) ;
- le bouton est désactivé (`frontend/src/components/sprint/SprintStartValidation.vue:41-43`).

La sélection est un préfixe du backlog. Pour écarter cette seule tâche, il faut donc :
- soit revenir en arrière et réordonner ;
- soit placer la borne au-dessus, ce qui écarte aussi les tâches suivantes.

Or la spec dit « exclue du démarrage », pas « bloque le démarrage ».

## Décision à prendre

Par défaut :
- le démarrage reste possible ;
- les tâches en violation `missing_required_story_points` sont exclues et listées comme telles dans l'écran de validation (`excludedTaskIds` existe déjà dans la réponse) ;
- une sélection vide après exclusion reste refusée.

Consigner la décision dans `Kanbai.md` §15.

## Travail attendu (si la décision par défaut est retenue)

1. Dans `SprintStartValidation` / `SprintStart`, exclure ces tâches au lieu de refuser, sous les mêmes verrous, avec la même revérification au moment réel du démarrage.
2. Les tâches non Ready restent un motif de refus, ou d'exclusion selon la décision.
3. Front : afficher les tâches exclues et laisser démarrer.
4. Mettre à jour `docs/api.md`.

## DoD

- [ ] Test fonctionnel : une sélection de 3 tâches dont une sans story points obligatoires démarre avec 2 occurrences, et la réponse liste la tâche exclue.
- [ ] Test : une sélection dont toutes les tâches seraient exclues est refusée.
- [ ] Test Vitest de l'écran de validation.
- [ ] La décision est consignée dans `Kanbai.md` §15.
