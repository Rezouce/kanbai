# TASK 193 — Sprint clôturé : afficher les valeurs figées à la clôture

**Origine** : Kanbai.md TASK 055 (« Les données propres à chaque occurrence sont affichées »), TASK 056 (« Les informations d'un sprint ne sont pas modifiées par les changements ultérieurs de la tâche »). Décision §15 TASK 156 (projet, titre et assignés figés à la clôture). Audit de conformité du 2026-11-17.

**Priorité** : mineure.

**Dépend de** : aucune.

## Constat

- Où :
  - `frontend/src/components/sprint/ClosedSprintView.vue` (vers la ligne 48) affiche `item.task.title`, c'est-à-dire la vue courante de la tâche, alors que son docblock annonce « never the current task » ;
  - `GET /api/sprints/{id}` (`src/Controller/Api/ClosedSprintController.php`, vers les lignes 95 et 110) n'expose ni le titre, ni le projet, ni les assignés figés : `SprintOccurrenceViewFactory::occurrence()` ne les inclut pas ;
  - pourtant les filtres projet et assigné de cet endpoint portent sur ces valeurs figées (`src/Service/Sprint/ClosedSprintConsultation.php`, vers les lignes 110 et 128).
- Scénario 1 : une tâche est renommée après la clôture. « Sprints clôturés » montre le nouveau titre, alors que le rapport de réunion du même sprint montre l'ancien (`MeetingReport.php`, vers la ligne 96).
- Scénario 2 : filtre sur l'assigné X. Une ligne est retenue sur l'assignation figée, mais rien d'affiché ne montre X : les assignés ne sont pas affichés et la tâche a été réassignée depuis.
- TASK 156 n'impose explicitement l'affichage figé que pour le rapport de réunion ; la vue des sprints clôturés présente pourtant les mêmes données et filtre déjà sur les valeurs figées.

## Travail attendu

1. Exposer dans `GET /api/sprints/{id}`, par occurrence, le titre, le projet (id, nom) et les assignés (id, nom, avatar, dans l'ordre) figés à la clôture, à côté de la vue courante de la tâche (`task`), qui reste pour le lien vers le détail.
2. Dans `ClosedSprintView.vue`, afficher ces valeurs figées (titre, projet, assignés), et garder le lien vers le détail de la tâche.
3. Mettre à jour `docs/api.md` et le faux backend `fakeClosedSprintBackend.ts` pour qu'il renvoie la même forme que le vrai.

## DoD

- [ ] Test fonctionnel : après la clôture, renommer la tâche, changer son projet et ses assignés ; `GET /api/sprints/{id}` renvoie les valeurs figées et la vue courante.
- [ ] Test Vitest : `ClosedSprintsView` affiche le titre, le projet et les assignés figés.
- [ ] `docs/api.md` à jour (`ApiDocumentationTest` vert).
