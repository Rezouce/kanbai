# TASK 151 — Afficher les avatars dans les historiques

**Origine** : Kanbai.md :
- TASK 002 : « Les avatars sont référencés de façon à ce que leur remplacement soit visible partout, y compris dans les historiques » ;
- TASK 017 : « Son nom et son avatar restent visibles dans les historiques » ;
- TASK 016 et 033 sur le même sujet.

Audit du 2026-11-13.

**Priorité** : majeure. Ces DoD ne sont pas observables dans l'interface.

**Dépend de** : aucune.

## Constat

- Le backend expose l'URL d'avatar versionnée (`?v=`, TASK 081) dans toutes les vues résumées de développeur (`DeveloperSummaryView`) : créateur, assignés, approbateurs, auteurs de commentaires, auteurs des blocages et de l'archivage.
- Le frontend n'affiche l'avatar qu'à trois endroits :
  - les assignés, dans le détail de la tâche (`frontend/src/components/task/TaskDetail.vue:115`) ;
  - la liste des développeurs ;
  - les paramètres du compte.
- Partout ailleurs, seul le nom apparaît :
  - auteurs de commentaires : `TaskComments.vue:142` ;
  - approbateurs : `TaskDetail.vue:136` ;
  - auteurs des blocages : `TaskDetail.vue:146` et `TaskHistory.vue:65-67` ;
  - auteur de l'archivage : `TaskHistory.vue:21` ;
  - assignés sur les cartes Kanban et dans le backlog (leurs types portent pourtant déjà `avatar`) ;
  - membres d'équipe ;
  - page de clôture ;
  - rapport de réunion.

## Travail attendu

1. Créer un petit composant `DeveloperBadge.vue` qui affiche l'avatar et le nom, avec les initiales quand l'avatar est absent. L'utiliser partout où un développeur est affiché.
2. Vérifier qu'un compte désactivé s'affiche avec son nom et son avatar, sans filtrage côté client.

## DoD

- [ ] Un test Vitest couvre le composant, avec et sans avatar.
- [ ] Des tests Vitest des vues concernées vérifient la présence de l'`<img>` d'avatar pour :
  - l'auteur d'un commentaire ;
  - l'auteur d'un blocage ;
  - l'auteur d'un archivage ;
  - les approbateurs.
- [ ] Après remplacement de l'avatar, qui produit une nouvelle URL versionnée, les historiques affichent la nouvelle image. L'URL vient de l'API ; le client ne la met pas en cache.
