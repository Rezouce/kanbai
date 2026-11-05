# TASK 101 — Historique de capacité et page de clôture de sprint (interface, clôture définitive)

**Origine** : Kanbai.md, TASK 047 (historique de capacité), 052 (préparation de clôture), 053 (commentaires de modification des story points), 054 (clôture définitive).

**Dépend de** : TASK 079, TASK 099 (écran sprint).

## Constat

- Le backend est conforme pour les quatre tâches (`GET /api/teams/{id}/sprint-capacity-history`, règles de clôture `SprintClosingRule`, service de clôture définitive).
- `SprintCapacityHistory.vue` n'est pas monté (`PROGRESS.md` le reconnaît).
- `frontend/src/components/sprint/SprintClosingPreparation.vue:133-136` est correct mais non monté. Le premier clic « Terminer sprint » n'est pas câblé.
- `closeSprint` (`frontend/src/api/sprints.ts:381`) n'a aucun appelant : le second clic de clôture définitive est impossible.

## Travail attendu

1. Afficher l'historique de capacité (jusqu'à quatre derniers sprints clôturés, volume Not planned séparé, rien s'il n'existe aucun sprint clôturé) dans l'écran de démarrage de sprint.
2. Bouton « Terminer sprint » : premier clic ouvre la page de préparation de clôture, qui ne liste que les tâches du sprint, avec titre, assignés, statut actuel, story points prévus, total initial.
3. Saisie des story points réalisés (obligatoires, 0 accepté, peuvent dépasser le total) et des story points restants révisés (obligatoires et > 0 si non Done, = 0 si Done). Toute modification de story points exige un commentaire.
4. Second clic « Terminer sprint » sur la page validée : appel de clôture définitive, avec confirmation qui précise que le sprint ne peut plus être rouvert.

## Définition de « terminé » (DoD)

- [ ] L'historique de capacité s'affiche, au plus quatre sprints, et n'apparaît pas s'il n'existe aucun sprint clôturé.
- [ ] La page de clôture ne liste que les tâches du sprint, avec les valeurs initiales visibles.
- [ ] Les story points réalisés sont obligatoires, 0 est accepté.
- [ ] Les story points restants respectent les règles Done / non Done.
- [ ] Toute modification de story points exige un commentaire.
- [ ] Le second clic clôture définitivement le sprint ; il ne peut plus être rouvert.
- [ ] Tests Vitest sur la page de clôture et tests fonctionnels du parcours complet.
