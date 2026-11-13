# TASK 172 — Robustesse des outils MCP

**Origine** :
- Kanbai.md TASK 064 (« Le DoD est obligatoire et non vide » ; « L'équipe est obligatoire et doit être une équipe du développeur authentifié »).
- Kanbai.md §15 (« Le serveur MCP doit exposer des outils suffisamment descriptifs pour permettre aux agents de comprendre les erreurs »).
- Point ouvert de la TASK 064 dans `PROGRESS.md`.

Audit du 2026-11-13.

**Priorité** : mineure.

**Dépend de** : aucune. Le verrou de `add_comment` est traité par la TASK 154.

## Constat

1. **DoD fait seulement d'espaces Unicode.**
   - `src/Service/Task/McpTaskCreation.php:53` teste `'' === trim(PlainTextExtractor::fromDocument($dod))`.
   - `trim()` n'enlève que les blancs ASCII.
   - Un DoD composé uniquement d'espaces insécables (U+00A0), d'autres espaces Unicode ou de U+200B est donc accepté.
   - Ailleurs, le code utilise `/[^\s\p{Z}]/u` : `src/Service/Comment/Comments.php:231`, `src/Domain/Sprint/SprintClosingRule.php:77`.
2. **Appartenance à l'équipe vérifiée hors verrou.**
   - `hasMember()` est appelé avant la transaction et avant le verrou d'équipe de `TaskCreation` (`McpTaskCreation.php:50-53`).
   - Un retrait concurrent de l'équipe laisse donc passer la création.
   - Le message `notMember` distingue une équipe existante d'une équipe inconnue, ce qui révèle l'existence d'un ID.
3. **Exceptions non converties en `ToolCallException`.**
   - Toute exception absente de la liste attrapée par chaque outil devient l'erreur JSON-RPC générique « Error while executing tool » (`vendor/mcp/sdk/src/Server/Handler/Request/CallToolHandler.php:154-160`).
   - Exemples : erreur d'entrée/sortie du stockage pendant `create_task` ou `add_comment`, violation de clé étrangère (voir TASK 154).

## Travail attendu

1. Factoriser le test « texte non vide » dans une seule fonction : par exemple `PlainTextDocument::isBlank()`, ou une méthode de `PlainTextExtractor`. L'utiliser dans les trois endroits.
2. Revérifier l'appartenance à l'équipe sous le verrou d'équipe pris par `TaskCreation`, par exemple via un garde passé en paramètre, comme pour `start_task` (TASK 065).
3. Renvoyer le même message pour une équipe inconnue et pour une équipe dont le développeur n'est pas membre.
4. Dans chaque outil MCP, convertir les exceptions inattendues en `ToolCallException` avec un message générique mais explicite (« Internal error, the operation was not applied »), et journaliser le détail sans le jeton.

## DoD

- [ ] Test MCP : `create_task` avec un DoD composé uniquement de U+00A0 est refusé.
- [ ] Test : un développeur retiré de l'équipe pendant la création est refusé (test de concurrence ou garde testé unitairement).
- [ ] Test MCP : une équipe inconnue et une équipe dont le développeur n'est pas membre donnent le même message.
- [ ] Test MCP : une exception de stockage simulée renvoie une erreur d'outil lisible.
