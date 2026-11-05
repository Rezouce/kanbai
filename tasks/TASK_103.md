# TASK 103 — Filtres combinables sur le backlog, le Kanban et les sprints clôturés (interface)

**Origine** : Kanbai.md, TASK 057 (filtres combinables).

**Dépend de** : TASK 092, TASK 096, TASK 102.

## Constat

- Le backend est conforme : filtres project, type, assignee, team, status, répétables (`src/Repository/TaskRepository.php:216-237`, `src/Service/Sprint/ClosedSprintConsultation.php:76-100`).
- Le frontend n'a que le modèle : `frontend/src/api/taskFilters.ts` (`createViewFilterStore`, `:74`) n'est importé par aucun composant. Aucun contrôle de filtre n'existe.

## Travail attendu

1. Barre de filtres réutilisable : projet, type, assigné, équipe, statut. Chaque filtre accepte plusieurs valeurs ; les filtres se combinent.
2. Un état de filtre par vue (backlog, Kanban, sprints clôturés), conservé pendant la session. Les filtres d'une vue n'affectent pas les autres.
3. Les filtres ne modifient ni les données ni l'ordre du backlog.

## Définition de « terminé » (DoD)

- [ ] Les filtres sont présents sur le backlog, le Kanban et les sprints clôturés.
- [ ] Plusieurs valeurs peuvent être choisies pour un même filtre, et les filtres se combinent.
- [ ] Chaque vue conserve son propre état de filtre.
- [ ] Les filtres ne modifient pas l'ordre réel du backlog.
- [ ] Tests Vitest sur le store de filtres et sur la barre, et test fonctionnel de la requête.
