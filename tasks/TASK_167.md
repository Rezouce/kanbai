# TASK 167 — Autocomplétion : signaler un projet archivé

**Origine** : Kanbai.md TASK 020 (« La saisie d'un nom de projet dans l'interface doit proposer les projets existants en autocomplétion. Un nouveau nom crée un nouveau projet » ; « Les projets archivés ne sont pas proposés pour les nouvelles tâches »). Audit du 2026-11-13.

**Priorité** : mineure. Le message affiché est trompeur, mais le backend applique bien la règle.

**Dépend de** : aucune.

## Constat

- Le frontend prévoit un message pour les projets archivés. `frontend/src/components/project/ProjectAutocomplete.vue:22-31, 50-51, 110-113` attend des projets archivés dans la réponse de `GET /api/projects?q=` et affiche alors « projet archivé, réactivez-le ».
- Le backend ne renvoie jamais ces projets. `src/Repository/ProjectRepository.php:53-66` (`searchActiveByName`, appelé par `src/Controller/Api/ProjectController.php:42-44`) ne renvoie que les projets actifs. `isArchived` n'est donc jamais vrai.

Scénario qui échoue :
1. L'utilisateur tape le nom exact d'un projet archivé.
2. L'interface affiche « Un nouveau projet « X » sera créé ».
3. À l'envoi, `TaskCreation` refuse (422, projet archivé : `src/Service/Task/TaskCreation.php:337-338`).

## Travail attendu

1. Choisir l'une des deux options :
   - **Côté API** : renvoyer aussi les projets archivés dont le nom correspond, marqués `archived: true`, pour que l'autocomplétion les signale sans les proposer. L'option est réservée à cet usage, par exemple via un paramètre `includeArchived` ; l'autocomplétion de création ne doit jamais sélectionner un projet archivé.
   - **Côté client** : à défaut, interroger la liste complète avant d'annoncer une création.
2. Corriger le comportement du composant et mettre à jour `docs/api.md`.

## DoD

- [ ] Test fonctionnel : la recherche renvoie un projet archivé correspondant, marqué comme tel (si l'option API est retenue).
- [ ] Test Vitest : saisir le nom d'un projet archivé affiche « projet archivé, réactivez-le » et non « nouveau projet ».
