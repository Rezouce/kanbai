# TASK 108 — Compléter les tests unitaires des règles métier

**Origine** : Kanbai.md, TASK 073 (tests unitaires métier).

## Constat

- Les restrictions MCP ne sont testées que de façon fonctionnelle (`tests/Functional/Mcp`). Aucun test sous `tests/Unit` ne les couvre.
- `src/Service/Task/ReadyForWork.php:38` (`isReady`) n'a pas de test unitaire. Seul le booléen de `SprintStartRule` est testé.
- Aucun test unitaire de `TaskDeletion`. `tests/Unit` couvre la suppression douce des types et l'archivage des équipes et projets.

## Travail attendu

1. Extraire, si nécessaire, les règles en fonctions pures (ou mocker les repositories) pour les rendre testables unitairement.
2. Ajouter des tests unitaires pour : les restrictions MCP (liste des outils, absence d'opérations interdites), `ReadyForWork::isReady` (non bloquée, approvals, créateur exclu, comptes désactivés), les règles de suppression et d'archivage de `TaskDeletion`.
3. Vérifier que les autres DoD de TASK 073 (ready, approvals du créateur, comptes désactivés, règles type/équipe, transitions, blocages, sélection, story points) ont bien une couverture unitaire ; compléter là où il n'y en a pas.

## Définition de « terminé » (DoD)

- [ ] Les tests unitaires couvrent les restrictions MCP.
- [ ] Les tests unitaires couvrent `ReadyForWork::isReady`.
- [ ] Les tests unitaires couvrent les règles de suppression et d'archivage.
- [ ] Chaque point de la liste de TASK 073 a au moins un test unitaire identifiable.
- [ ] La suite reste verte.
