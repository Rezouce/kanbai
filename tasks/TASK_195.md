# TASK 195 — Compteur d'approvals aligné sur Ready for work

**Origine** : Kanbai.md TASK 037 (« Le créateur ne compte jamais comme approbateur »), TASK 038 (« Le nombre d'approvals est actualisé immédiatement »), TASK 070 (« Les approvals sont affichés »). Audit de conformité du 2026-11-17.

**Priorité** : mineure (ne se manifeste que si de telles lignes existent en base).

**Dépend de** : aucune.

## Constat

- Où : `src/Service/Task/TaskViewFactory.php` (vers la ligne 92) expose `approvalCount: $task->countApprovals()`, le nombre brut de lignes. `frontend/src/components/task/TaskDetail.vue` (vers la ligne 134) affiche `approvalCount / requiredApprovals`.
- `ReadyForWork::countApprovers()` (`src/Service/Task/ReadyForWork.php`, vers les lignes 100 à 110) exclut au contraire les approbations du créateur, que le code qualifie de « legacy ».
- Aucune contrainte en base ni migration n'empêche ou ne nettoie ces lignes.
- Scénario : une ligne d'approbation du créateur existe (donnée ancienne, insertion manuelle, restauration). Avec 1 approbation requise, la fiche affiche « 1 / 1 » alors que la tâche n'est pas Ready for work.

## Travail attendu

1. Exposer un `approvalCount` calculé par la même règle que Ready for work (une seule source : `ReadyForWork` ou une méthode partagée), dans l'API REST, la vue MCP de `get_task` et partout où le compteur est rendu.
2. Vérifier en base s'il existe des approbations du créateur. Si oui, décider entre une migration de données qui les supprime (et une contrainte qui les empêche, par exemple un trigger ou un `CHECK` via une colonne dénormalisée) ou le seul alignement du compteur. Consigner le choix dans `Kanbai.md` §15.

## DoD

- [ ] Test fonctionnel : une approbation du créateur insérée directement en base n'est comptée ni dans `approvalCount` du détail ni dans Ready for work.
- [ ] La même règle est utilisée pour `approvalCount` et pour Ready for work (pas de seconde implémentation).
- [ ] `docs/api.md` et `docs/mcp.md` précisent le sens de `approvalCount`.
