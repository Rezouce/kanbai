# TASK 174 — Corrections techniques diverses

**Origine** :
- Kanbai.md TASK 035 et TASK 036 (contrat du réordonnancement).
- TASK 038 et TASK 075.
- Points ouverts de la TASK 040 dans `PROGRESS.md`.

Audit du 2026-11-13.

**Priorité** : mineure.

**Dépend de** : aucune.

## Constat

1. **Corps JSON invalide sur le réordonnancement : 400 au lieu de 422**
   - `src/Controller/Api/TaskBacklogPositionController.php:56` attrape `\JsonException`.
   - Or `Request::toArray()` lève `Symfony\Component\HttpFoundation\Exception\JsonException`.
   - Un corps JSON malformé, ou qui n'est pas un objet, renvoie donc 400 au lieu du 422 `{"error"}` documenté.
   - Les contrôleurs de statut, de blocage et de déblocage importent la bonne classe.
2. **`TaskApprovals` ferme l'EntityManager sur un refus métier**
   - `src/Service/Task/TaskApprovals.php:49, 66` utilise `wrapInTransaction()`.
   - Cette méthode ferme l'EntityManager sur toute exception, y compris les refus métier `CreatorCannotApproveException` et `TaskLockedAfterClosingException`.
   - Les autres services évitent ce piège avec une transaction DBAL explicite (voir le commentaire de `TaskBlocking.php:54`).
   - Tout code qui réutilise l'EntityManager plus loin dans la même requête, ou dans un worker, échouerait.
3. **Backlog en N+1**
   - `src/Controller/Api/TeamBacklogController.php:68` appelle `TaskViewFactory::create()` pour chaque tâche.
   - Chaque appel relance `ReadyForWork::isReady()` et une recherche d'association, soit environ deux requêtes par tâche.
   - La valeur `BacklogEntry::readyForWork`, déjà calculée en lot par `evaluateMany()`, n'est pas utilisée.
   - `TaskViewFactory::createMany()` existe déjà (utilisé par le Kanban).

## Travail attendu

1. Importer la bonne `JsonException` dans `TaskBacklogPositionController`.
2. Remplacer `wrapInTransaction()` par une transaction DBAL explicite dans `TaskApprovals`, sur le modèle de `TaskBlocking`.
3. Construire les items du backlog via `createMany()`, ou réutiliser `BacklogEntry::readyForWork`.

## DoD

- [ ] Test fonctionnel : `PUT /api/tasks/{id}/backlog-position` avec le corps `{` renvoie 422 `{"error"}`.
- [ ] Test : après un refus `CreatorCannotApproveException`, l'EntityManager reste ouvert (`isOpen()`).
- [ ] Test : le nombre de requêtes de `GET /api/teams/{id}/backlog` ne dépend plus du nombre de tâches. Utiliser le collecteur Doctrine du profiler en test, ou un compteur de requêtes.
