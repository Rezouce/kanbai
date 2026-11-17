# TASK 200 — MCP : équipes archivées, désactivation, journaux et documentation

**Origine** :
- Kanbai.md TASK 063 (tâches des sprints actifs des équipes du développeur), TASK 059 et 060 (« La désactivation invalide immédiatement les accès MCP »), TASK 077 (documentation MCP).
- Décisions §15 TASK 172 (3) (« le détail étant journalisé sans les arguments ni le jeton »), TASK 179, TASK 184.

Audit de conformité du 2026-11-17.

**Priorité** : mineure.

**Dépend de** : décision produit pour le point 1 (règle par défaut proposée ci-dessous).

## Constat

1. **`list_available_tasks` ignore les équipes archivées, alors que `start_task` les accepte**
   - Où : `src/Service/Task/AvailableTaskList.php` (vers la ligne 29) : `findByMember($developer, includeArchived: false)`. `src/Service/Task/McpTaskStart.php` (vers les lignes 46 à 55 et 83) et `TaskRetrieval` ne regardent pas l'archivage de l'équipe.
   - Depuis TASK 184, une équipe archivée peut garder un sprint actif. Ses tâches To do non assignées n'apparaissent jamais dans la liste, mais `start_task` les démarre et `get_task` annonce `availableTools: ["start_task"]`.
   - Scénario : l'équipe A a un sprint actif, puis est archivée. Un agent membre de A reçoit `[]` de `list_available_tasks`, puis démarre une tâche de ce sprint avec `start_task`.
2. **Écritures MCP possibles juste après une désactivation**
   - Où : `src/Service/Task/McpTaskCreation.php`, `src/Service/Comment/McpCommentAddition.php`, `src/Service/Task/McpTaskFinish.php`. Seul `TaskAssignments::assignSelf` (utilisé par `start_task`) revérifie `isActive()` sous verrou.
   - Un appel `create_task`, `add_comment` ou `finish_task` authentifié juste avant le commit de la désactivation aboutit. Fenêtre étroite.
3. **Le message d'exception journalisé peut contenir des arguments de l'agent**
   - Où : `src/Mcp/ToolFailures.php` (vers les lignes 25 à 29) journalise l'exception complète (message et exceptions chaînées).
   - Les messages PostgreSQL ou DBAL (`DETAIL: Key (...)=(...)`, erreurs de syntaxe JSON) peuvent reprendre des valeurs des arguments (titre, contenu). Le jeton n'est pas concerné.
   - À vérifier : quelles erreurs la base peut réellement produire sur ces chemins.
4. **`docs/mcp.md` laisse entendre qu'OPTIONS passe sans jeton**
   - Où : `docs/mcp.md` (vers la ligne 14 : « `GET` and `DELETE` also need a token »), contre `config/packages/security.yaml` (vers la ligne 60) : `^/mcp` exige `IS_AUTHENTICATED` pour toutes les méthodes.
   - Une requête OPTIONS sans `Authorization` (preflight CORS par exemple) reçoit 401. Déduit de la configuration, à confirmer par une requête.

## Décision à prendre (point 1)

- **(a)** La liste inclut les sprints actifs des équipes archivées du développeur (règle par défaut proposée : cohérent avec TASK 184, qui garde ce sprint vivant jusqu'à sa clôture, et avec `start_task`).
- **(b)** Les équipes archivées sont exclues partout : `start_task` les refuse aussi et `get_task` ne propose plus `start_task`.

Consigner la décision dans `Kanbai.md` §15.

## Travail attendu

1. Point 1 : appliquer la décision dans `AvailableTaskList` (ou `McpTaskStart`), en gardant une seule règle partagée entre la liste, `start_task` et `availableTools`.
2. Point 2 : revérifier `isActive()` du développeur du jeton sous verrou (ou relire sa ligne en base dans la transaction) dans `McpTaskCreation`, `McpCommentAddition` et `McpTaskFinish`, comme `assignSelf`.
3. Point 3 : journaliser la classe de l'exception, son code et la trace, sans les messages bruts des exceptions DBAL/PDO (ou en les tronquant à la partie avant `DETAIL`).
4. Point 4 : corriger `docs/mcp.md` (toutes les méthodes exigent le jeton, OPTIONS compris), ou laisser passer OPTIONS sans jeton si un client en a besoin (décision consignée).

## DoD

- [ ] Test fonctionnel MCP : selon la décision, la tâche To do non assignée du sprint actif d'une équipe archivée est listée et démarrable, ou ni listée ni démarrable ; `availableTools` est cohérent.
- [ ] Test d'intégration : un développeur désactivé entre l'authentification et l'écriture ne crée ni tâche, ni commentaire, et ne termine pas de tâche.
- [ ] Test : une défaillance DBAL d'un outil ne journalise pas une valeur d'argument (titre de test reconnaissable absent du log).
- [ ] `docs/mcp.md` à jour (`McpToolsDocumentationTest` vert) ; `Kanbai.md` §15 à jour.
