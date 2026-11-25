# TASK 202 — CLI npm : conversion Markdown ↔ TipTap

Gravité : évolution. Dépend de 201 (contrat dans `tasks/201-cli-socle.md`, section `src/richtext/index.ts`). Parallélisable avec 203, 204 et 205.

## Périmètre

Fichiers : `cli/src/richtext/**` et `cli/test/richtext/**` uniquement. Ne pas ajouter de dépendance (`markdown-it` est déjà installé par 201).

Implémenter `markdownToDoc` et `docToMarkdown` (et compléter `FileCollector` si 201 ne l'a pas fait), sans changer leurs signatures : 204 les appelle déjà.

## Règles

- Le document produit doit être accepté par `src/Service/RichText/RichTextValidator.php` (lire le fichier) :
  - nœuds autorisés : `paragraph`, `heading` (`attrs.level` entier 1–6), `text`, `bulletList`, `orderedList`, `listItem`, `blockquote`, `codeBlock`, `hardBreak`, `horizontalRule`, `image`, `attachment` ;
  - marques : `bold`, `italic`, `underline`, `strike`, `code`, `link` (`href` http(s) avec hôte, ou `mailto:`) ;
  - côté MCP, `image` / `attachment` référencent un fichier envoyé par `attrs.fileIndex` (0-based dans `files`), réécrit en `attachmentId` par le serveur. Vérifier dans `src/Service/Task/McpTaskCreation.php`, `src/Service/Comment/McpCommentAddition.php`, `src/Domain/Attachment/InlineFiles.php` et `src/Domain/RichText/FileReferences.php` les attributs exacts attendus.
- Markdown → TipTap :
  - `![alt](chemin/local.png)` : fichier ajouté au `FileCollector` (chemin relatif au `baseDir`), nœud `image` avec `fileIndex` ;
  - fichier non image : syntaxe lien `[nom](attachment:chemin/local.pdf)` → nœud `attachment` avec `fileIndex` ;
  - image en URL http(s) : non supportée par le serveur → erreur explicite (`UsageError`, code 2) ; un lien http(s) normal → marque `link` ;
  - lien non autorisé (ex. `javascript:`) → `UsageError` ;
  - HTML brut : désactivé (texte littéral) ; tableaux : non supportés par le serveur → `UsageError` avec un message qui le dit ;
  - `~~barré~~` → `strike` ; souligné : pas de syntaxe Markdown standard, non requis ;
  - Markdown vide ou blanc → document vide (`{"type":"doc","content":[]}`), le serveur décide (DoD obligatoire, etc.).
  - Vérifier où se placent `image` / `attachment` dans le schéma TipTap du frontend (`frontend/src`, extensions de l'éditeur : inline ou bloc) et produire la même structure que l'éditeur web.
- TipTap → Markdown (`docToMarkdown`) : rendu lisible de tous les nœuds/marques ci-dessus ; `image` / `attachment` avec `attachmentId` rendus `![alt](attachment:<id>)` / `[nom](attachment:<id>)` pour que l'agent sache quoi passer à `kanbai attachment get <id>`. `null` → chaîne vide. Nœud inconnu : rendre son texte, ne jamais lever.

## DoD

- Tests vitest couvrant chaque nœud et marque dans les deux sens, les erreurs listées, le partage d'un `FileCollector` entre deux documents (description + DoD, index stables), et un aller-retour Markdown → TipTap → Markdown sur un exemple réaliste.
- Au moins un test de compatibilité : quelques documents produits sont comparés à des fixtures JSON de documents acceptés par le serveur (s'inspirer des tests PHP sur le texte riche ou de `tests/Functional/Mcp/TaskCreationFilesTest.php`).
- `cd cli && npm test && npm run type-check` passent.
