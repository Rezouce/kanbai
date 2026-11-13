# TASK 156 — Rapport de réunion : sprint actif et données figées

**Origine** : Kanbai.md TASK 058 (« Créer une vue HTML destinée à présenter un sprint lors d'une réunion manager », « Le rendu doit refléter le sprint et les filtres actuellement sélectionnés »), et TASK 056 (« Les informations d'un sprint ne sont pas modifiées par les changements ultérieurs de la tâche »). Audit du 2026-11-13.

**Priorité** : majeure, sous réserve de la décision produit.

**Dépend de** : décision produit. À coordonner avec TASK 168, qui touche le même service.

## Constat

1. Le rapport n'existe que pour un sprint clôturé.
   - `GET /api/sprints/{id}/meeting-report` passe par `ClosedSprintConsultation::get()`, qui lève `SprintNotClosedException` pour un sprint actif (`src/Service/Sprint/ClosedSprintConsultation.php:48-50`, appelé par `src/Service/Sprint/MeetingReport.php:39`). Le serveur répond alors 409.
   - Le seul lien vers le rapport se trouve dans `frontend/src/views/ClosedSprintsView.vue:114`. `KanbanView.vue` n'en contient aucun.
   - Un manager ne peut donc pas présenter le sprint en cours.
2. Plusieurs colonnes du rapport d'un sprint clos prennent la valeur courante de la tâche au lieu de celle figée à la clôture.
   - Projet, titre et assignés sont lus sur la tâche (`MeetingReport.php:44, 88-92`).
   - Le filtre « assigné » porte lui aussi sur les assignés courants (`ClosedSprintConsultation.php:92-97`).
   - Réassigner ou renommer une tâche après la clôture modifie donc le rapport d'un sprint clos.
   - Seul le type est figé (`typeAtEntry`).

## Décisions à prendre

Valeurs par défaut :
- **Sprint actif** : oui, le rapport est disponible pour le sprint actif. Pour une tâche non encore clôturée, statut de fin, réalisés et restants valent « — ».
- **Données figées** :
  - figer projet, titre et assignés à la clôture du sprint, dans de nouveaux champs de `SprintOccurrence` remplis par `recordClosing()`, et les afficher ;
  - pour un sprint actif, afficher les valeurs courantes.

Consigner les deux décisions dans `Kanbai.md` §15.

## Travail attendu

1. Autoriser `meeting-report` pour un sprint actif : ne plus passer par `ClosedSprintConsultation::get()`, ou bien lui ajouter un mode qui accepte un sprint actif.
2. Ajouter dans `KanbanView.vue` un lien « Vue réunion » vers `/sprints/:id/meeting`, qui transmet les filtres actifs du Kanban, comme le fait déjà `ClosedSprintsView`.
3. Si le figement est retenu :
   - créer une migration qui ajoute les colonnes et les remplit pour les occurrences des sprints déjà clos, à partir de l'état courant, en le documentant ;
   - lire ces colonnes dans `MeetingReport` et dans le filtre « assigné » des sprints clos.
4. Mettre à jour `docs/api.md`.

## DoD

- [ ] Test fonctionnel : `GET /api/sprints/{id}/meeting-report` sur un sprint actif répond 200 avec les colonnes attendues.
- [ ] Test Vitest : le lien du Kanban ouvre la vue réunion avec les filtres actifs.
- [ ] Si le figement est retenu, test fonctionnel : renommer ou réassigner une tâche après la clôture ne change pas le rapport du sprint clos.
- [ ] Les décisions sont consignées dans `Kanbai.md` §15.
