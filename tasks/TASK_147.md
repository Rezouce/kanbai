# TASK 147 — Refuser le déblocage d'une tâche archivée

**Origine** : Kanbai.md, TASK 034 (« Une tâche archivée ne peut pas être restaurée »), TASK 042 et 043, et décision de la TASK 118 (tâche archivée en lecture seule). Audit du 2026-11-13.

**Priorité** : majeure. Une tâche en lecture seule peut être modifiée, et un cas produit une erreur 500.

**Dépend de** : aucune. À coordonner avec TASK 152, qui modifie aussi `TaskActions.php`.

## Constat

Une tâche bloquée en sprint actif reste bloquée après la clôture du sprint (TASK 043) et revient au backlog. Comme `TaskDeletionRule::decide()` (`src/Domain/Task/TaskDeletionRule.php:28-46`) ne refuse pas une tâche bloquée, on peut l'archiver. Ensuite :
- `src/Service/Task/TaskActions.php:45` calcule `'unblock' => $blocked` sans tester l'archivage, donc le bouton « Débloquer » reste affiché.
- `src/Service/Task/TaskUnblocking.php:61-80` ne contrôle pas l'archivage. Un assigné peut donc débloquer une tâche archivée, ce qui écrit un `TaskBlockage` et modifie le statut.
- Pour un non-assigné qui choisit `self` ou `replace_first`, `TaskAssignments::assertNotArchived` lève `ArchivedTaskException`. `src/Controller/Api/TaskUnblockController.php:74-85` n'intercepte pas cette exception, d'où une **erreur HTTP 500**.

## Travail attendu

1. Dans `TaskUnblocking::unblock()`, sous le verrou de la tâche, refuser une tâche archivée avec `ArchivedTaskException`, la même exception que les autres écritures (cf. TASK 118).
2. Dans `TaskUnblockController`, convertir `ArchivedTaskException` en réponse 409, au même format que les autres contrôleurs qui la traitent (chercher les usages existants).
3. Dans `TaskActions`, remplacer le calcul par `'unblock' => $blocked && !$archived`.
4. Vérifier qu'aucun autre service d'écriture sur une tâche n'oublie le contrôle d'archivage : statut, blocage, approbations, commentaires, pièces jointes. Signaler ceux trouvés.
5. Documenter la réponse 409 du déblocage dans `docs/api.md`.

## DoD

- [ ] Test fonctionnel, scénario commun : tâche bloquée, sprint clôturé, tâche archivée. `POST /api/tasks/{id}/unblock` envoyé par un assigné → 409, et le blocage reste actif.
- [ ] Même scénario, requête envoyée par un non-assigné avec `{"assignment":"self"}` → 409, et non plus 500.
- [ ] Pour une tâche archivée et bloquée, `GET /api/tasks/{id}` renvoie `actions.unblock` à `false`.
