# TASK 168 — Afficher et filtrer le type d'origine dans les historiques de sprint

**Origine** : Kanbai.md :
- TASK 021 et 025 : « L'historique des sprints conserve le type original » ;
- TASK 024 : « L'historique des sprints conserve le type d'origine ».

Audit du 2026-11-13.

**Priorité** : mineure.

**Dépend de** : aucune. À coordonner avec les TASK 156 et 158.

## Constat

- **Donnée disponible.** Le type d'origine est stocké dans `SprintOccurrence::typeAtEntry` et exposé dans `occurrence.typeAtEntry` (`src/Service/Sprint/SprintOccurrenceViewFactory.php:36`).
- **Affichage.** Seul le rapport de réunion l'affiche (`frontend/src/components/sprint/MeetingReportView.vue:61`). Le type n'apparaît pas dans :
  - `frontend/src/components/sprint/ClosedSprintView.vue:44-60` ;
  - `frontend/src/components/task/TaskHistory.vue`.
- **Filtre « type » des sprints clôturés et du rapport.** Il compare le type courant de la tâche (`src/Service/Sprint/ClosedSprintConsultation.php:83`, `src/Controller/Api/ClosedSprintController.php:69-71`), alors que la ligne affiche le type d'origine. Ses options ne listent que les types non supprimés.

Scénario qui échoue : après la suppression globale de « Bugfix », l'écran des sprints clôturés ne permet ni de voir ni de filtrer les tâches entrées comme « Bugfix ».

## Travail attendu

1. Afficher `typeAtEntry` dans `ClosedSprintView.vue` et dans chaque participation de `TaskHistory.vue`.
2. Sur les sprints clôturés et le rapport de réunion, faire porter le filtre `type` sur `typeAtEntry`.
3. Proposer dans les options les types présents dans le sprint, y compris les types supprimés (cf. TASK 158).
4. Mettre à jour `docs/api.md` (sémantique du filtre `type` par vue).

## DoD

- [ ] Test fonctionnel : sur un sprint clos dont une tâche a changé de type ensuite, `?type=<ancien>` renvoie la tâche et `?type=<nouveau>` ne la renvoie pas.
- [ ] Tests Vitest : le type d'origine est affiché dans le sprint clôturé et dans l'historique.
