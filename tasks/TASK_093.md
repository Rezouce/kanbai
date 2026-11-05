# TASK 093 — Réordonnancement du backlog (drag-and-drop, menu clic droit) et protection des tâches en sprint actif

**Origine** : Kanbai.md, TASK 036 (réordonnancement du backlog).

**Dépend de** : TASK 092 (écran backlog).

## Constat

1. **Interface absente** : aucun composant de drag-and-drop ni de menu contextuel. `moveBacklogTask` (`frontend/src/api/backlog.ts:48`) n'est pas appelé. Le clic droit ne propose ni « Mettre en haut » ni « Mettre à la fin ».
2. **Bug backend** : `src/Service/Task/BacklogReordering.php:254-260` redistribue les positions sur tous les emplacements de l'équipe, y compris les tâches en sprint actif. `store()` (`:275-279`) écrit ces positions. Exemple : une tâche A en sprint actif en position 0, si C est déplacée avant A, A passe à la position 1. La spec dit « une tâche en sprint actif ne peut pas être réordonnée » ; son rang ne doit pas changer.

## Travail attendu

1. Backend : ne persister que les tâches réellement déplacées, et ne jamais modifier la position d'une tâche en sprint actif. Si un déplacement franchit une tâche en sprint actif, soit le refuser (409), soit contourner ces tâches de façon stable. Choisir et documenter la règle ; la spec ne tranche pas explicitement.
2. Interface : drag-and-drop dans la liste du backlog (ou alternative équivalente au clavier), désactivé pour les tâches en sprint actif.
3. Menu contextuel au clic droit avec « Mettre en haut du backlog » et « Mettre à la fin du backlog ».
4. Les filtres actifs ne doivent pas modifier involontairement les positions des tâches masquées : le réordonnancement porte sur l'ordre réel, pas sur la vue filtrée.

## Définition de « terminé » (DoD)

- [ ] Tout développeur peut réordonner les tâches par drag-and-drop ou équivalent.
- [ ] La nouvelle position est persistée et visible par les autres utilisateurs après rechargement.
- [ ] Une tâche en sprint actif ne peut pas être réordonnée et son rang ne change pas quand d'autres sont déplacées (test d'intégration sur le cas de l'exemple ci-dessus).
- [ ] Le clic droit propose « Mettre en haut » et « Mettre à la fin ».
- [ ] Les filtres ne modifient pas les positions des tâches masquées.
- [ ] Tests Vitest sur le menu et le drag-and-drop, tests fonctionnels sur le rang des tâches en sprint.
