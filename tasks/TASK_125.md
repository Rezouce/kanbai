# TASK 125 — Revérifier l'archivage sous verrou dans finish_task

**Origine** : Kanbai.md, TASK 066 (passage en Done via MCP), 062 (tâche archivée hors périmètre MCP), 075 (concurrence). Audit du 2026-11-09.

**Priorité** : faible.

**Dépend de** : aucune.

## Constat

- `src/Service/Task/McpTaskFinish.php:42` vérifie l'archivage **avant** le verrou.
- Le callback sous verrou (`:47-53`) ne revérifie pas l'archivage.
- Scénario : T est archivée entre la lecture et le verrou ; `finish_task` la passe en Done.
- `McpTaskStart.php:52-54` le fait correctement : c'est la référence.

## Travail attendu

1. Ajouter la revérification de l'archivage (et de l'état bloqué) dans le callback sous verrou de `McpTaskFinish`, comme dans `McpTaskStart`.
2. Retourner l'erreur MCP « Task not found. » (isError), comme les autres cas hors périmètre (TASK 062).

## Définition de « terminé » (DoD)

- [ ] Test de concurrence simulé : archivage entre lecture et verrou → `finish_task` échoue et la tâche reste inchangée.
- [ ] Le cas nominal de `finish_task` reste vert (`AgentJourneyTest`).
- [ ] Aucun autre outil MCP n'a le même trou (vérifié par grep des `lockById` et callbacks des `src/Service/Task/Mcp*.php`).
