# TASK 092 — Écran du backlog par équipe

**Origine** : Kanbai.md, TASK 035 (backlog par équipe).

**Dépend de** : TASK 079 (routage), TASK 094 (affichage du tag Ready for work), TASK 107 (menus).

## Constat

- L'API est conforme : `GET /api/teams/{id}/backlog`, tri par position, Done et sprint actif masqués par défaut, filtres sans modification de l'ordre (`src/Service/Task/Backlog.php:30-52`).
- `frontend/src/App.vue:111-114` n'affiche que le titre « Backlog ». `fetchBacklog` (`frontend/src/api/backlog.ts:68`) n'est appelé nulle part.

## Travail attendu

1. Liste ordonnée des tâches de l'équipe sélectionnée, dans l'ordre de la position (la première = priorité la plus haute).
2. Masquage par défaut des tâches Done et de celles présentes dans un sprint actif, avec possibilité de les afficher.
3. Chaque ligne : titre, projet, type, assignés, story points, statut, tag Ready for work, tag Blocked.
4. Les filtres (TASK 103) ne changent pas l'ordre réel.
5. Ouverture du détail (TASK 106) au clic.

## Définition de « terminé » (DoD)

- [ ] Le backlog affiche uniquement les tâches de l'équipe sélectionnée.
- [ ] Les tâches sont ordonnées par position, plus haut = plus prioritaire.
- [ ] Done et tâches en sprint actif sont masquées par défaut.
- [ ] L'équipe sélectionnée est conservée lors de la prochaine connexion.
- [ ] Les filtres n'altèrent pas l'ordre réel.
- [ ] Tests Vitest sur la liste et test fonctionnel sur le masquage par défaut.
