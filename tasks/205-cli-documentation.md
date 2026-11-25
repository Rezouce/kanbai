# TASK 205 — CLI npm : documentation et instructions pour agents

Gravité : évolution. Dépend de 201 (surface figée). Parallélisable avec 202, 203 et 204.

## Périmètre

Fichiers : `docs/cli.md` (nouveau), `cli/README.md` (nouveau), `cli/AGENT.md` (nouveau, instructions à coller dans l'`AGENTS.md`/`CLAUDE.md` d'un projet ou à charger comme skill), un lien depuis `README.md` (racine) et `docs/mcp.md`, et une entrée dans `Kanbai.md` §15. Ne pas toucher au code de `cli/src`.

## Contenu

- `docs/cli.md` (en français, comme le reste de `docs/`) : rôle du CLI (client du serveur MCP, pas un nouveau backend), installation (`npm install -g ./cli` ou tarball `npm pack`, Node ≥ 20), configuration (`kanbai config set`, `KANBAI_URL`, `KANBAI_TOKEN`, priorités, emplacement du fichier, jeton depuis les paramètres du compte), chaque commande avec un exemple, Markdown supporté et syntaxe des fichiers (`![](chemin)`, `[nom](attachment:chemin)`, `--file`), codes de sortie, quand préférer le MCP (clients sans shell : Claude Desktop, claude.ai), sécurité du jeton.
- `cli/README.md` : version courte (installation, configuration, liste des commandes), renvoi vers `docs/cli.md`.
- `cli/AGENT.md` : consignes concises pour un agent : flux type (lister → `task get` → `task start` → travail → `comment add` → `task finish`), `--json` pour parser, Markdown long dans un fichier passé en `@fichier`, pièces jointes avec `attachment get -o`, codes de sortie, ne jamais afficher le jeton.
- `Kanbai.md` §15 : décision « CLI npm client du serveur MCP » au format des entrées existantes (règle par défaut, décision produit à valider).

## Source de vérité

Contrat : `tasks/201-cli-socle.md` ; conversion Markdown : `tasks/202-cli-richtext.md` ; commandes : 203 et 204. Les implémentations tournent en parallèle : en fin de tâche, relire `cli/src` et aligner la doc sur ce qui est réellement livré (options, messages, codes), ou lister les écarts.

## DoD

- Les exemples correspondent à la surface réelle (`node cli/dist/bin.js --help` et l'aide de chaque commande, après `npm run build`).
- Aucun changement de contrat serveur (`McpToolsDocumentationTest` et `ApiDocumentationTest` non impactés).
