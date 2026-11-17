# TASK 184 — Permettre de clôturer le sprint actif d'une équipe archivée

**Origine** : Kanbai.md TASK 052 et 054 (« Terminer sprint »), §15 TASK 150 (« backlog, Kanban… restent accessibles et les tâches modifiables » pour une équipe archivée). Audit complémentaire TASK 182 du 2026-11-17.

**Priorité** : majeure (le sprint reste ouvert indéfiniment).

**Dépend de** : aucune.

## Constat

- `TeamManagement::archive()` n'interdit pas d'archiver une équipe qui a un sprint actif.
- Le backend accepte ensuite la clôture de ce sprint : `SprintClosing`, `SprintClosingPreparation` et `SprintClosingRecording` ne contrôlent pas l'archivage de l'équipe.
- Le frontend, lui, ne propose jamais la clôture :
  - `frontend/src/views/BacklogView.vue` (vers les lignes 138 à 142) calcule `activeSprintTeamId` à partir de `GET /api/sprints/team-options` ;
  - cette route ne liste que les équipes actives (`SprintTeamSelection::options()` → `TeamRepository::findAllOrderedByName()` sans `includeArchived`) ;
  - le bouton « Terminer sprint » (vers la ligne 865) n'apparaît donc pas pour une équipe archivée.
- Le Kanban de l'équipe archivée affiche pourtant le sprint en cours.
- Autre défaut au même endroit : si `fetchSprintTeamOptions()` échoue, le `.catch(() => [])` masque aussi le bouton, sans message.

## Travail attendu

Choisir entre deux options et consigner le choix dans Kanbai.md §15 :

1. Refuser l'archivage d'une équipe qui a un sprint actif (409, documenté, bouton « Archiver » désactivé ou refus affiché dans l'écran des équipes).
2. Garder l'archivage possible, et déduire le sprint actif de l'équipe affichée d'une source qui ne filtre pas les équipes archivées, par exemple `sprint` dans `GET /api/teams/{id}/kanban`, ou une lecture de la clôture.

Dans les deux cas :
- afficher une erreur quand le chargement de l'état du sprint échoue ;
- mettre à jour `docs/api.md`.

## DoD

- [ ] Selon l'option choisie :
  - option 1 : un test HTTP montre le refus d'archiver une équipe dont un sprint est actif ;
  - option 2 : un test Vitest monte `BacklogView` pour une équipe archivée avec un sprint actif, et « Terminer sprint » est proposé.
- [ ] Un test Vitest couvre l'échec du chargement : un message est affiché.
- [ ] La décision est consignée dans §15.
