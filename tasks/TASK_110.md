# TASK 110 — Rendre l'édition d'une tâche accessible depuis l'interface

**Origine** : Kanbai.md, TASK 026 (création), 027 (éditeur riche), 070 (détail de tâche). Audit du 2026-11-09.

**Priorité** : haute.

**Dépend de** : aucune.

## Constat

- Le bouton « Edit » du détail de tâche émet un événement `edit` (`frontend/src/components/task/TaskDetail.vue:203`), mais `TaskDetailView.vue:301-317` ne l'écoute pas. Cliquer ne produit aucun effet.
- `frontend/src/components/task/TaskContentEditor.vue` (titre, description, DoD, story points) n'est monté nulle part.
- Résultat : le titre, la description, le DoD et les story points ne sont plus modifiables depuis l'interface, alors que l'API `PATCH /api/tasks/{id}` existe et est validée côté backend.

## Travail attendu

1. Brancher le bouton « Edit » sur l'ouverture de `TaskContentEditor` dans `TaskDetailView.vue` (ou dans le panneau de détail).
2. Permettre l'édition du titre, de la description, du DoD et des story points, en respectant les règles : tâche archivée, tâche dans un sprint actif (verrouillée, 409), tâche bloquée (verrouillée).
3. Afficher les erreurs renvoyées par le backend (409, 422) de façon explicite, sans perte de saisie.
4. Après sauvegarde, recharger la tâche depuis l'API (le tag Ready for work et les approvals peuvent changer, cf. TASK 031).
5. Si le bouton doit être masqué pour une tâche verrouillée, le faire, mais le backend reste l'autorité.

## Définition de « terminé » (DoD)

- [ ] Le bouton « Edit » ouvre l'éditeur sur une tâche modifiable (backlog ou sprint non actif).
- [ ] Titre, description, DoD et story points se modifient et sont persistés après rechargement de la page.
- [ ] Une tâche dans un sprint actif ou bloquée n'offre pas l'édition, et si une requête est envoyée quand même, le message d'erreur du backend est affiché.
- [ ] Une modification du titre sur une tâche Ready for work fait disparaître le tag Ready for work après sauvegarde (cohérence avec TASK 031).
- [ ] Test Vitest : clic sur « Edit » monte `TaskContentEditor` et déclenche l'appel `PATCH`.
- [ ] Test Vitest (vue parente) : une erreur 409 est affichée sans effacer la saisie.
- [ ] Aucun fichier de `frontend/src/components/task/TaskContentEditor.vue` n'est laissé orphelin.
