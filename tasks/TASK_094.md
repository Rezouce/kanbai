# TASK 094 — Affichage du tag Ready for work sur les listes

**Origine** : Kanbai.md, TASK 037 (calcul Ready for work).

**Dépend de** : TASK 092 (backlog), TASK 096 (Kanban).

## Constat

- Le backend calcule le tag correctement (`src/Service/Task/ReadyForWork.php:38-50`, `:67-95`).
- Le tag n'apparaît que dans `frontend/src/components/task/TaskDetail.vue:27`, composant non monté. Aucune liste (backlog, Kanban) ne l'affiche.

## Travail attendu

1. Afficher le tag « Ready for work » sur chaque carte du backlog et du Kanban, à partir du champ `readyForWork` déjà fourni par l'API.
2. Afficher le tag « Blocked » en complément quand la tâche est bloquée (le blocage remplace visuellement le statut, TASK 041).
3. Le tag est un indicateur calculé : il ne se modifie pas depuis l'interface.

## Définition de « terminé » (DoD)

- [ ] Le tag Ready for work est visible sur les cartes du backlog et du Kanban quand la tâche le mérite.
- [ ] Une tâche bloquée n'affiche jamais Ready for work.
- [ ] Le tag disparaît après une action qui retire la condition (test Vitest sur le rendu).
