# TASK 084 — Écrans de gestion des types et des règles type/équipe

**Origine** : Kanbai.md, TASK 021 (gestion globale des types), 022 (association aux équipes), 023 (règles type/équipe), 024 (dissociation avec réaffectation), 025 (suppression globale avec réaffectation).

**Dépend de** : TASK 079 (routage).

## Constat

- Le backend couvre toutes ces opérations (`/api/task-types`, associations, règles, `GET /api/task-types/{id}/deletion-impact`, `DELETE` avec `replacementTaskTypeId`).
- Aucun écran « Types » : la section n'est pas rendue (`frontend/src/App.vue:111-121`).
- L'endpoint `deletion-impact` n'est consommé par rien, donc l'avertissement « toutes les tâches seront affectées » (TASK 025) n'est jamais affiché.
- Pas de sélecteur de périmètre de réaffectation (« toutes les tâches » ou « non terminées ») à la dissociation (TASK 024).

## Travail attendu

1. Liste globale des types ; création et renommage.
2. Pour une équipe : association et dissociation de types (réservé aux membres de l'équipe), édition des règles (approvals ≥ 0, story points obligatoires) avec les valeurs par défaut affichées.
3. Dissociation : si des tâches utilisent le type, obliger le choix d'un type de remplacement associé à l'équipe et d'un périmètre explicite (toutes / non terminées), puis appeler l'API.
4. Suppression globale : dialogue de confirmation alimenté par `deletion-impact` (nombre de tâches, équipes concernées), choix obligatoire d'un remplaçant, puis `DELETE`.
5. Point d'arbitrage (TASK 021) : la spec dit « la suppression globale nécessite de dissocier le type de toutes les équipes », alors que `src/Service/TaskType/TaskTypeGlobalDeletion.php:96-97` supprime silencieusement les associations. Trancher : soit exiger la dissociation explicite (refus 409 tant que des associations existent), soit documenter que TASK 025 prime. Dans les deux cas, l'interface doit l'afficher.

## Définition de « terminé » (DoD)

- [ ] Tout développeur peut créer et renommer un type depuis l'interface.
- [ ] Seul un membre d'une équipe peut associer ou dissocier un type de cette équipe.
- [ ] Les règles type/équipe sont modifiables, avec les valeurs par défaut (2 approvals, story points obligatoires) affichées.
- [ ] La dissociation refuse sans réaffectation explicite, et le périmètre est choisi par l'utilisateur.
- [ ] La suppression globale affiche l'avertissement (toutes les tâches, équipes concernées) avant confirmation.
- [ ] Les messages d'erreur 409/422 sont affichés.
- [ ] La décision sur la dissociation implicite est prise et documentée.
- [ ] Tests Vitest sur les dialogues et tests fonctionnels sur les parcours.
