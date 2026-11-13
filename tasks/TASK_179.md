# TASK 179 — MCP : points à arbitrer sur `get_task` et `start_task`

**Origine** :
- Kanbai.md TASK 062 : récupération d'une tâche.
- Kanbai.md TASK 063 : liste limitée aux équipes du développeur.
- Kanbai.md TASK 065 : passage en In progress.
- Kanbai.md §15 : outils suffisamment descriptifs pour comprendre les règles de transition.

Audit du 2026-11-13.

**Priorité** : mineure. Le code est conforme à la lettre de la DoD ; il s'agit de décisions à prendre.

**Dépend de** : décision produit.

## Constat

### 1. `start_task` sans restriction d'équipe

Un agent peut démarrer, et donc s'auto-assigner, une tâche non assignée d'une équipe dont son développeur n'est pas membre. En revanche, `list_available_tasks` se limite aux équipes du développeur.

Ce comportement est conforme à la DoD 065 et documenté (`docs/mcp.md`, section `start_task`), mais il est incohérent avec la TASK 063.

### 2. `get_task` mal adapté à un agent

`get_task` renvoie le détail de l'interface (`TaskDetailViewFactory`), ce qui pose trois problèmes :
- **Bloc `actions` trompeur** : il décrit des actions (éditer, supprimer…) que le MCP n'offre pas.
- **Liens de pièces jointes inutilisables** : les `url` pointent sous `/api` et sont inaccessibles avec le jeton MCP. C'est documenté, et l'outil `get_attachment` compense.
- **Sprint actif non indiqué** : la réponse ne dit pas si la tâche est dans un sprint actif. L'agent ne peut donc pas anticiper un refus de `start_task` ou de `finish_task` (décision TASK 119).

## Décision à prendre

Valeurs par défaut :
- `start_task` refuse une tâche hors des équipes du développeur, avec le même message que les autres refus.
- `get_task` :
  - retire `actions` ;
  - ajoute `inActiveSprint` (booléen) et `availableTools`, la liste des outils MCP applicables (`start_task`, `finish_task`) ;
  - remplace les `url` de pièces jointes par l'identifiant à passer à `get_attachment`.

Consigner la décision dans §15.

## Travail attendu

1. Appliquer la décision dans `src/Mcp/TaskStartTool.php` et `McpTaskStart`, en vérifiant l'appartenance sous le verrou d'équipe (même garde que la TASK 172).
2. Appliquer la décision dans `src/Mcp/TaskRetrievalTool.php`, avec une vue MCP dédiée si nécessaire.
3. Mettre à jour `docs/mcp.md` et `src/Mcp/README.md`.

## DoD

- [ ] Test MCP : `start_task` sur une tâche d'une autre équipe est refusé (si retenu).
- [ ] Test MCP : `get_task` contient `inActiveSprint` et ne contient plus `actions` (si retenu).
- [ ] `McpToolsDocumentationTest` est vert.
- [ ] La décision est consignée dans §15.
