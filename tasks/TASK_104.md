# TASK 104 — Vue HTML de réunion manager : routage, filtres et libellé Not planned

**Origine** : Kanbai.md, TASK 058 (affichage HTML de réunion manager).

**Dépend de** : TASK 079, TASK 102, TASK 103.

## Constat

- `frontend/src/components/sprint/MeetingReportView.vue` existe et respecte les colonnes demandées et l'absence de DoD, mais n'est pas routé et n'a aucun contrôle de filtre.
- Côté API, `src/Service/Sprint/MeetingReport.php:90` renvoie `statusAtStart: null` pour les tâches ajoutées en cours de sprint. Le libellé « Not planned » n'est posé que par la vue (`MeetingReportView.vue:24`). La spec demande que le statut initial de ces tâches soit « Not planned ».

## Travail attendu

1. Router la vue de réunion manager sur une URL dédiée d'un sprint clôturé (ou du sprint sélectionné), accessible depuis la liste des sprints clôturés.
2. Appliquer les filtres actifs de la vue (TASK 103), et refléter le sprint sélectionné.
3. Décider du contrat API : renvoyer `not_planned` explicitement pour `statusAtStart` et `statusExpected` des tâches ajoutées, plutôt que `null` puis un libellé d'interface. Mettre à jour `docs/api.md`.
4. Vérifier : statut attendu calculé au début (In progress si prévu < estimé, Done sinon), jamais Blocked ; commentaires de blocage, de modification de story points et de suppression visibles si pertinents.

## Définition de « terminé » (DoD)

- [ ] La vue est accessible et représente le sprint sélectionné.
- [ ] Les filtres actifs sont appliqués.
- [ ] Les colonnes demandées sont affichées ; le DoD n'est jamais affiché.
- [ ] Le statut initial des tâches ajoutées en cours de sprint est Not planned, côté API comme à l'écran.
- [ ] Le statut attendu n'est jamais Blocked.
- [ ] Les story points initiaux et révisés sont distingués.
- [ ] Tests Vitest et test fonctionnel sur le contrat de réponse.
