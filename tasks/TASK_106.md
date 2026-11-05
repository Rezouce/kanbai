# TASK 106 — Panneau de détail d'une tâche (accessible et complet)

**Origine** : Kanbai.md, TASK 070 (détail d'une tâche), TASK 043 (restrictions des tâches bloquées, affichage).

**Dépend de** : TASK 079 (routage), TASK 086 (rendu riche).

## Constat

- `frontend/src/components/task/TaskDetail.vue` n'est importé nulle part hors de son spec. Le panneau n'est donc pas atteignable depuis l'application.
- `TaskDetail.vue:46, 48, 98` passe la description, le DoD et les commentaires par `plainText()`. Le contenu riche (mise en forme, images) n'est pas rendu.
- Les actions proposées dans le panneau (`TaskDetail.vue:112-127`) ne sont câblées à aucune API.
- `PROGRESS.md` (ligne 070) signale aussi que `edit` et `changeTeam` ignorent l'archivage. Non vérifié dans le code : à contrôler.

## Travail attendu

1. Monter le panneau de détail depuis le backlog, le Kanban et les sprints clôturés (page ou panneau latéral, à choisir). URL dédiée `/tasks/:id` pour pouvoir partager le lien.
2. Afficher : titre, description riche, DoD riche, projet, équipe, type, story points, assignés, approvals, tags Ready for work et Blocked, commentaires (TASK 088), pièces jointes (TASK 087), historique de blocage (TASK 098), historique des sprints (TASK 102).
3. Rendre le contenu riche en lecture seule avec le même schéma que l'éditeur (TASK 086).
4. Afficher les actions selon `actions` fournies par l'API (ex. `edit`, `statusTargets`, `assign`, `approve`) et masquer le reste.
5. Contrôler que `edit` et `changeTeam` tiennent compte de l'archivage, et corriger si besoin.

## Définition de « terminé » (DoD)

- [ ] Le détail est accessible depuis le backlog, le Kanban et les sprints clôturés, via une URL partageable.
- [ ] Tous les champs demandés sont affichés.
- [ ] La description et le DoD sont rendus avec leur mise en forme et leurs images.
- [ ] Les tags Ready for work et Blocked sont affichés si applicables.
- [ ] Les actions affichées respectent l'état de la tâche (statut, blocage, sprint, archivage).
- [ ] Tests Vitest sur le rendu et test fonctionnel sur l'accès au détail.
