# TASK 119 — Décider et encadrer les transitions de statut hors sprint actif

**Origine** : Kanbai.md, TASK 040 (transitions de statut), règle transverse 11 (une tâche dans un sprint actif est verrouillée), 066. Audit du 2026-11-09. **Décision produit requise** avant implémentation.

**Priorité** : moyenne.

**Dépend de** : aucune.

## Constat

- `src/Service/Task/TaskStatusTransition.php:58-100` n'interdit que le passage d'un Done hors sprint actif (`:76`).
- Une tâche non assignée du backlog peut donc passer en In progress (auto-assignation, `:86-88`) puis en Done, sans sprint. La spec ne le prévoit pas.
- Kanbai.md:1426 (MCP) exige qu'une tâche passe en Done uniquement si elle est assignée à l'agent et dans un sprint.

## Travail attendu

1. Proposer la règle par défaut suivante, à valider : les transitions de statut ne sont autorisées que pour une tâche **dans un sprint actif** ; hors sprint, la tâche reste To do et ne peut pas être démarrée.
2. Si la règle est validée : refuser les transitions hors sprint actif avec 409 `status_transition_outside_active_sprint`, et aligner les outils MCP `start_task` et `finish_task`.
3. Si la règle est refusée : documenter explicitement dans `Kanbai.md` §15 le comportement retenu, et ajouter les tests qui le figent.
4. Mettre à jour la table de transitions et ses tests unitaires (`TaskStatusTransitionTableTest`).

## Définition de « terminé » (DoD)

- [ ] La règle retenue est écrite dans `docs/api.md` et dans une note de `Kanbai.md` §15.
- [ ] Une tâche de backlog ne peut pas passer en In progress ni en Done (si la règle est retenue) : test Symfony.
- [ ] Une tâche d'un sprint actif garde son comportement actuel (non-régression des tests `StatusTransitionApiTest`).
- [ ] Les outils MCP `start_task` et `finish_task` appliquent la même règle (`AgentJourneyTest`).
