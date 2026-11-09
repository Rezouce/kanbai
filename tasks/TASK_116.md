# TASK 116 — Ne pas réécrire les positions des tâches masquées lors du réordonnancement

**Origine** : Kanbai.md, TASK 036 (réordonnancement), règle DoD « les filtres n'entraînent pas de modification involontaire des positions des tâches masquées ». Audit du 2026-11-09.

**Priorité** : moyenne.

**Dépend de** : aucune.

## Constat

- `src/Service/Task/BacklogReordering.php:293-298` et `:319-324` décalent les positions des tâches voisines, y compris les tâches Done masquées par défaut.
- L'ordre relatif n'est pas modifié, mais chaque déplacement réécrit `backlogPosition` de tâches qui n'ont pas été touchées.
- La DoD demande que les positions des tâches masquées ne soient pas modifiées involontairement.

## Travail attendu

1. Revoir l'algorithme de repositionnement pour ne modifier que la tâche déplacée, en utilisant une position fractionnaire ou un renumérotage limité, à condition que l'ordre global reste strictement identique.
2. Si un renumérotage est nécessaire, il ne doit toucher que les tâches visibles du périmètre (ou documenter la contrainte).
3. Conserver les opérations `top`, `bottom`, `before`, `after` de `PUT /api/tasks/{id}/backlog-position`.
4. Rester sous verrou équipe pour la concurrence (TASK 075).

## Définition de « terminé » (DoD)

- [ ] Déplacer une tâche de l'ordre `A, B(Done), C` vers la fin ne modifie pas la position de `B(Done)`, tant que l'ordre global est correct (test d'intégration).
- [ ] L'ordre global affiché après déplacement est identique à l'attendu (tests existants conservés).
- [ ] Les tests de concurrence du backlog restent verts.
- [ ] Le comportement est documenté dans `docs/api.md`.
