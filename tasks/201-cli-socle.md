# TASK 201 — CLI npm : socle du paquet et contrat commun

Gravité : évolution. Première tâche de la série 201 à 206 (CLI `kanbai`), à faire **seule et avant les autres** : elle fixe le contrat que 202 à 206 implémentent en parallèle.

## Contexte

Les agents IA travaillent aujourd'hui sur Kanbai via le serveur MCP (`POST /mcp`, `docs/mcp.md`, `src/Mcp/README.md`). On ajoute un **client en ligne de commande, distribué via npm**, pour les agents qui ont un shell (Claude Code, Codex…). Le CLI **n'est pas un nouveau backend** : c'est un client du serveur MCP existant (même jeton Bearer, mêmes règles métier, mêmes refus). Le serveur MCP reste en place, inchangé.

Ce que le CLI apporte par rapport à l'appel MCP direct :
- fichiers : chemins locaux au lieu de base64 (envoi et réception) ;
- contenu riche : Markdown au lieu de JSON TipTap ;
- sortie lisible et compacte par défaut, JSON brut avec `--json`.

## Emplacement et choix techniques

- Dossier `cli/` à la racine du dépôt, paquet npm autonome (son propre `package.json` et `package-lock.json`), sans lien avec `frontend/`.
- Nom du paquet : `@kanbai/cli`, binaire `kanbai`. Publication sur un registre : hors périmètre (installation via `npm install -g ./cli` ou `npm pack`).
- Node ≥ 20, ESM, TypeScript strict. Build vers `cli/dist/` (tsc ou tsup), `dist/` ignoré par git.
- Dépendances (toutes ajoutées par **cette** tâche, les tâches suivantes n'en ajoutent pas) :
  - `@modelcontextprotocol/sdk` (client + `StreamableHTTPClientTransport`) ;
  - `commander` ;
  - `markdown-it` (+ `@types/markdown-it`) pour la tâche 202 ;
  - dev : `typescript`, `vitest`, `@types/node`, et l'outil de build retenu.
- Scripts npm : `build`, `test` (`vitest run`), `type-check` (`tsc --noEmit`).

## Contrat commun (à implémenter ici pour le socle, à respecter par 202 à 206)

### Configuration et authentification

- URL du serveur : option `--url`, sinon `KANBAI_URL`, sinon fichier de config. URL de base de l'application (ex. `https://kanbai.internal`) ; le CLI appelle `<url>/mcp`.
- Jeton MCP personnel : option `--token`, sinon `KANBAI_TOKEN`, sinon fichier de config.
- Fichier de config : `$XDG_CONFIG_HOME/kanbai/config.json` (défaut `~/.config/kanbai/config.json`, `%APPDATA%\kanbai\config.json` sous Windows). Écrit par `kanbai config set --url <url> --token <token>` avec des droits restreints (0600 hors Windows). `kanbai config show` affiche l'URL et le jeton masqué (4 derniers caractères).
- Le jeton n'apparaît jamais dans une sortie, un message d'erreur ou une trace.

### Commandes (surface figée)

| Commande | Outil MCP | Tâche |
|---|---|---|
| `kanbai config set --url <url> --token <token>` / `kanbai config show` | — | 201 |
| `kanbai tasks available` | `list_available_tasks` | 203 |
| `kanbai task get <id>` | `get_task` | 203 |
| `kanbai task prepare` | `prepare_task_creation` | 203 |
| `kanbai attachment get <id> [-o <chemin\|dossier\|->]` | `get_attachment` | 203 |
| `kanbai task create --title <t> --team <id> --type <id> --project <id> --dod <md> [--description <md>] [--file <chemin>]...` | `create_task` | 204 |
| `kanbai task start <id>` | `start_task` | 204 |
| `kanbai task finish <id>` | `finish_task` | 204 |
| `kanbai comment add <taskId> --message <md> [--file <chemin>]...` | `add_comment` | 204 |

- Option globale `--json` : imprime le `structuredContent` brut (JSON indenté) sur stdout, rien d'autre.
- Les options qui prennent du Markdown (`--dod`, `--description`, `--message`) acceptent `@<chemin>` (lire un fichier) et `-` (lire stdin, une seule option par appel).

### Codes de sortie

| Code | Cas |
|---|---|
| 0 | succès |
| 1 | refus métier : l'outil répond `isError: true` ; son texte est imprimé tel quel sur stderr |
| 2 | erreur d'usage : argument manquant ou invalide, fichier local illisible, Markdown non convertible |
| 3 | authentification (401), connexion impossible, réponse inattendue du serveur |

### Modules du socle (à créer ici)

- `src/config.ts` : résolution URL/jeton (option > env > fichier), lecture/écriture du fichier.
- `src/client.ts` : `KanbaiClient` avec `callTool(name: string, args: object): Promise<unknown>` qui renvoie le `structuredContent` ou lève `ToolError` (refus métier, code 1), `AuthError`/`ConnectionError` (code 3). Implémentation réelle via le SDK MCP (initialize + `tools/call`, en-tête `Authorization: Bearer`). Une interface `ToolCaller` permet d'injecter un faux client dans les tests.
- `src/errors.ts` : classes d'erreur portant leur code de sortie (`UsageError` = 2).
- `src/output.ts` : helpers d'affichage (stdout/stderr injectables pour les tests, mode `--json`).
- `src/cli.ts` : construction du programme commander, `run(argv, deps)` testable (deps = `ToolCaller`, stdout, stderr, stdin, fs/cwd si utile) ; `src/bin.ts` = point d'entrée (shebang).
- **Une fichier par commande**, déjà enregistré dans le programme avec un corps « non implémenté » (code 2, message `Not implemented yet.`), pour que 203 et 204 ne touchent **que** leurs fichiers :
  - `src/commands/tasksAvailable.ts`, `taskGet.ts`, `taskPrepare.ts`, `attachmentGet.ts` (203) ;
  - `src/commands/taskCreate.ts`, `taskStart.ts`, `taskFinish.ts`, `commentAdd.ts` (204) ;
  - chaque fichier exporte une fonction d'enregistrement `(program, deps) => void` déjà appelée par `cli.ts`, avec les options et arguments du tableau ci-dessus déjà déclarés.
- `src/input.ts` : lecture d'une valeur Markdown (`texte`, `@chemin`, `-`).
- `src/richtext/index.ts` : **contrat** de la tâche 202, avec des corps qui lèvent `Not implemented` :

  ```ts
  /** Fichiers locaux à envoyer, partagés entre plusieurs documents d'un même appel (description + DoD). */
  export class FileCollector {
    constructor(baseDir: string);
    /** Ajoute (ou retrouve) un fichier local, renvoie son index 0-based dans la liste `files` de l'outil. */
    add(path: string): number;
    /** Liste au format des outils MCP : [{ name, data: base64 }]. Lit les fichiers. */
    toToolFiles(): Promise<Array<{ name: string; data: string }>>;
  }
  /** Markdown -> document TipTap accepté par RichTextValidator. Images locales => nœud image avec attrs.fileIndex. */
  export function markdownToDoc(markdown: string, files: FileCollector): TipTapDoc;
  /** Document TipTap (description, DoD, commentaire renvoyés par get_task) -> Markdown pour l'affichage. */
  export function docToMarkdown(doc: TipTapDoc | null): string;
  ```

  `FileCollector` peut être implémentée complètement ici (elle ne dépend pas du Markdown) ; `markdownToDoc` et `docToMarkdown` restent pour 202.
- `test/helpers/` : `FakeToolCaller` (enregistre les appels, renvoie des réponses ou erreurs programmées) et un helper `runCli(argv, options)` qui renvoie `{ code, stdout, stderr }`.

## DoD

- `cd cli && npm ci && npm run build && npm test && npm run type-check` passent.
- Tests : résolution de config (priorités, fichier, masquage du jeton), codes de sortie, `--json`, chaque commande stub enregistrée répond `Not implemented yet.` avec le code 2, `FileCollector` (index stable, dédoublonnage, base64).
- `KanbaiClient` vérifié une fois contre un vrai serveur si l'environnement le permet (sinon, le signaler : la tâche 206 couvre l'intégration réelle). Vérifier en lisant `vendor/symfony/mcp-bundle` / la doc si le transport exige `Mcp-Session-Id` : le SDK le gère normalement.
- `.gitignore` : `cli/node_modules/`, `cli/dist/`.
- Aucun fichier hors de `cli/` et `.gitignore` n'est modifié.
