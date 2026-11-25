# TASK 203 — CLI npm : commandes de lecture

Gravité : évolution. Dépend de 201. Parallélisable avec 202, 204 et 205.

## Périmètre

Fichiers : `cli/src/commands/tasksAvailable.ts`, `taskGet.ts`, `taskPrepare.ts`, `attachmentGet.ts`, éventuellement `cli/src/format/read*.ts` (nouveau), et leurs tests sous `cli/test/commands/`. Ne pas modifier `cli.ts`, les modules du socle ni `src/richtext/` (si un changement y est nécessaire, le signaler au lieu de le faire). Ne pas ajouter de dépendance.

Contrat : `tasks/201-cli-socle.md`. Outils : `src/Mcp/README.md` et `docs/mcp.md` (formes exactes des réponses ; lire aussi `src/Mcp/*Tool.php` et les DTO renvoyés).

## Comportement

- `kanbai tasks available` : tableau compact, une ligne par tâche (id, statut, équipe, type, projet, story points, titre). Liste vide : message clair, code 0.
- `kanbai task prepare` : projets actifs puis équipes avec leurs types (ids visibles : ce sont les arguments de `task create`).
- `kanbai task get <id>` : en-tête (id, titre, statut, équipe, type, projet, story points, assignés, sprint actif, blocage, approvals), puis description et DoD en Markdown via `docToMarkdown` (contrat de 201, implémenté par 202 en parallèle : écrire les tests pour le résultat attendu, ils passeront une fois 202 livrée), commentaires (auteur, date, contenu Markdown), pièces jointes (id, nom, type, taille) et `availableTools` traduits en commandes (`kanbai task start <id>` / `kanbai task finish <id>`).
- `kanbai attachment get <id> [-o <cible>] [--force]` :
  - sans `-o` : écrit dans le dossier courant sous `originalName` (nom nettoyé : pas de séparateur de chemin, pas de `..`) ; refuse d'écraser un fichier existant sauf `--force` (code 2) ;
  - `-o <dossier>` : même chose dans ce dossier ; `-o <chemin>` : ce chemin exact ; `-o -` : contenu binaire sur stdout ;
  - imprime sur stdout (sauf `-o -`) le chemin écrit et les métadonnées, **jamais le base64** ;
  - `--json` : métadonnées sans `data` + champ `path` du fichier écrit.
- `<id>` non entier positif : `UsageError` (code 2) avant tout appel.
- Refus métier (`Task not found.`, `Attachment not found.`) : texte sur stderr, code 1.
- Langue : toutes les sorties du CLI (texte, en-têtes de tableau, messages d'erreur, aide) sont en anglais, comme les refus métier du serveur (décision d'harmonisation) ; les libellés cités ici en français décrivent le contenu, pas le texte exact.

## DoD

- Tests via `runCli` + `FakeToolCaller` : arguments envoyés à chaque outil, rendu texte, `--json`, codes de sortie, écriture de fichier (dossier temporaire), refus d'écrasement, nom de fichier malveillant (`../../x`).
- `cd cli && npm test && npm run type-check` passent.
