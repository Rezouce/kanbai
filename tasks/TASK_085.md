# TASK 085 — Formulaire de création de tâche dans le backlog

**Origine** : Kanbai.md, TASK 026 (création de tâches dans l'interface).

**Dépend de** : TASK 079, TASK 083 (autocomplétion projet), TASK 086 (éditeur riche).

## Constat

- Le backend `POST /api/tasks` et `GET /api/tasks/{id}` fonctionne (accepte `projectId` ou `projectName`).
- Aucun formulaire de création dans l'interface. Aucun appel à `POST /api/tasks` dans `frontend/src`.

## Travail attendu

1. Bouton « Nouvelle tâche » dans le backlog, ouvrant un formulaire.
2. Champs obligatoires : titre, projet (autocomplétion), équipe (équipe sélectionnée par défaut mais modifiable parmi les équipes actives), type (limité aux types associés à l'équipe choisie).
3. Champs facultatifs : description riche, DoD riche, story points estimés (décimal ≥ 0 accepté, vide accepté selon les règles).
4. Pas de champ assignés à la création.
5. Après création, la tâche apparaît en première position du backlog de son équipe.
6. Les erreurs de validation backend (titre, projet, type non associé) sont affichées sous les champs concernés.

## Définition de « terminé » (DoD)

- [ ] La création est impossible sans titre, projet, équipe et type (validation côté client et affichage des erreurs serveur).
- [ ] Le projet est choisi existant ou créé via l'autocomplétion.
- [ ] Le type proposé est limité aux types associés à l'équipe.
- [ ] La description et le DoD peuvent être vides.
- [ ] La tâche créée apparaît en tête du backlog et son statut est To do.
- [ ] Tests Vitest sur le formulaire et test fonctionnel du parcours de création.
