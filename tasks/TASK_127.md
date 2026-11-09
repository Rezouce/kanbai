# TASK 127 — Aligner l'affichage des actions de suppression et d'archivage des équipes sur les règles

**Origine** : Kanbai.md, TASK 018 (suppression uniquement si l'équipe n'a jamais eu de sprint ; archivage uniquement si elle en a eu un). Audit du 2026-11-09.

**Priorité** : moyenne.

**Dépend de** : aucune.

## Constat

- `src/Dto/TeamManagementView.php` (`fromTeam`) renvoie `delete: !hadSprint` et `archive` seulement si un sprint existe.
- `src/Service/Team/TeamManagement.php:115` refuse en plus la suppression s'il existe des tâches (choix d'orchestrateur, noté dans `PROGRESS.md`).
- Reproduction : créer une équipe, y ajouter une tâche, ne pas démarrer de sprint. `GET /api/teams/management` affiche « Supprimer » ; `DELETE` renvoie 409. L'équipe ne peut ni être archivée (pas de sprint) ni supprimée.

## Travail attendu

1. Trancher : la règle des tâches (« suppression refusée si tâches ») est-elle conservée ? Si oui, ajouter la condition à `TeamManagementView` ; si non, la retirer du service et des tests.
2. Dans les deux cas, proposer une action cohérente pour une équipe **sans sprint** mais **avec tâches** : soit « non supprimable, non archivable » (texte explicatif), soit archivage autorisé (à décider et documenter dans `Kanbai.md` §15).
3. Aucune action ne doit s'afficher si le backend la refusera.

## Définition de « terminé » (DoD)

- [ ] La décision est consignée dans `Kanbai.md` §15 (ou `docs/api.md`).
- [ ] `GET /api/teams/management` ne propose que les actions que le `DELETE`/`archive` accepteront (test Symfony).
- [ ] L'interface n'affiche pas « Supprimer » pour une équipe qui refusera (test Vitest).
- [ ] Cas équipe sans sprint et avec tâches couvert par un test.
