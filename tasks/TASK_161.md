# TASK 161 — Corriger la documentation MCP

**Origine** : Kanbai.md TASK 059 (« Les outils sont documentés »), TASK 077, et décision TASK 119 (§15 : transitions de statut seulement en sprint actif). Audit du 2026-11-13.

**Priorité** : majeure. Un agent IA qui suit la documentation se trompe.

**Dépend de** : aucune.

## Constat

### `docs/mcp.md`

- **Section `finish_task`, ligne 207.** La doc affirme : « An In progress task outside a sprint may be finished, as in the interface ».
  - C'est faux : `src/Service/Task/TaskStatusTransition.php:83-87` lève `StatusTransitionOutsideActiveSprintException`.
  - La description de l'outil le dit correctement (`src/Mcp/TaskFinishTool.php:34`).
- **Section `start_task`, lignes 182-196.** Elle ne mentionne pas l'exigence d'un sprint actif.

### `src/Mcp/README.md`

- **Lignes 35-36.** `add_comment` y est décrit avec « no image/attachment node ».
  - Le code accepte pourtant ces nœuds via `fileIndex` (`src/Service/Comment/Comments.php:86-110`).
  - La description de l'outil le dit correctement (`src/Mcp/CommentAdditionTool.php:33`).
- **Lignes 26-33.** Les entrées `start_task` et `finish_task` omettent le refus hors sprint actif.

Le test `McpToolsDocumentationTest` vérifie seulement que les outils sont listés, pas que leur description est exacte.

## Travail attendu

1. Corriger les deux fichiers en reprenant les règles du code et la décision §15 (TASK 119).
2. Relire l'ensemble de `docs/mcp.md` et `src/Mcp/README.md` outil par outil, en confrontant chaque affirmation à la description de l'outil (`src/Mcp/*Tool.php`) et au service appelé. Corriger tout autre écart trouvé.

## DoD

- [ ] Aucune affirmation de `docs/mcp.md` ni de `src/Mcp/README.md` ne contredit le code. Lister dans le commit les écarts corrigés.
- [ ] `McpToolsDocumentationTest` et `ApiDocumentationTest` restent verts.
