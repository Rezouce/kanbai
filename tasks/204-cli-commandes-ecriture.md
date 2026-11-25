# TASK 204 — CLI npm : commandes d'écriture

Gravité : évolution. Dépend de 201. Parallélisable avec 202, 203 et 205 ; utilise `markdownToDoc` / `FileCollector` de 202 via le contrat figé par 201.

## Périmètre

Fichiers : `cli/src/commands/taskCreate.ts`, `taskStart.ts`, `taskFinish.ts`, `commentAdd.ts`, éventuellement `cli/src/format/write*.ts` (nouveau), et leurs tests sous `cli/test/commands/`. Ne pas modifier `cli.ts`, les modules du socle ni `src/richtext/` (le signaler si nécessaire). Ne pas ajouter de dépendance.

Contrat : `tasks/201-cli-socle.md`. Outils : `src/Mcp/README.md`, `docs/mcp.md`, `src/Mcp/*Tool.php`.

## Comportement

- `kanbai task create --title --team --type --project --dod [--description] [--file]...` :
  - `--dod`, `--description` : Markdown (`texte`, `@fichier`, `-`), convertis par `markdownToDoc` avec **un seul** `FileCollector` partagé (`baseDir` = dossier du fichier Markdown si `@fichier`, sinon dossier courant) ;
  - `--file` : fichiers supplémentaires. Vérifier côté serveur (`McpTaskCreation`, `InlineFiles`) si un fichier non référencé est accepté ; s'il ne l'est pas, ajouter un nœud `attachment` à la fin de la description pour chaque `--file` (le documenter dans l'aide de la commande) ;
  - ids entiers obligatoires ; `storyPoints`, `assignees` non proposés (refusés par l'outil) ;
  - sortie : `Task <id> created: <title>` + commande suggérée `kanbai task get <id>` ; `--json` : la tâche renvoyée.
- `kanbai task start <id>` / `kanbai task finish <id>` : sortie courte (id, nouveau statut, assignés) ; refus métier sur stderr, code 1.
- `kanbai comment add <taskId> --message <md> [--file]...` : `content` via `markdownToDoc`, `files` via le collecteur ; les `--file` non référencés sont envoyés tels quels (l'outil les stocke comme pièces jointes du commentaire). Sortie : id du commentaire.
- Fichier local absent ou illisible : `UsageError` (code 2), **aucun appel** à l'outil.
- Si le serveur a une limite de taille documentée (`docs/mcp.md`, `docs/api.md`, config), la vérifier avant l'envoi avec un message clair.
- Langue : toutes les sorties du CLI (texte, en-têtes de tableau, messages d'erreur, aide) sont en anglais, comme les refus métier du serveur (décision d'harmonisation) ; les libellés cités ici en français décrivent le contenu, pas le texte exact.

## DoD

- Tests via `runCli` + `FakeToolCaller` : arguments exacts envoyés à chaque outil (dont `files` en base64 et `fileIndex` cohérents entre description et DoD), lecture `@fichier` et stdin, erreurs d'usage sans appel, refus métier (code 1), `--json`.
- Les tests qui dépendent du Markdown réel passent une fois 202 livrée (202 tourne en parallèle dans le même dossier ; vérifier en fin de tâche avec `npm test`).
- `cd cli && npm test && npm run type-check` passent.
