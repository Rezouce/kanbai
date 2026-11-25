# TASK 206 — CLI npm : test d'intégration contre le vrai serveur

Gravité : évolution. Dépend de 201 à 204 (à lancer une fois les commandes livrées).

## Périmètre

Fichiers : `bin/cli-e2e.ps1` (nouveau, sur le modèle de `bin/e2e.ps1`), `cli/test-e2e/**` (nouveau), script npm `e2e` dans `cli/package.json`, section « CLI » dans `README.md` (racine) pour lancer la suite. Corrections de bugs du CLI révélés par la suite : autorisées dans `cli/src`, chacune avec un test unitaire qui la reproduit.

## Comportement

`pwsh bin/cli-e2e.ps1 [-Token _cli] [-Port 8124]` :
1. crée et migre une base de test isolée (comme `bin/e2e.ps1`) ;
2. crée un développeur, une équipe, un projet, un type associé, un sprint actif avec une tâche To do (via `bin/console` ou un fixture dédié ; réutiliser ce que `bin/e2e.ps1` / `JourneyFixturesTrait` fait déjà) et récupère le jeton MCP du développeur (lire `app:developer:create`, `RegenerateMcpTokensCommand`) ;
3. démarre le serveur PHP intégré avec `MCP_ALLOWED_HOSTS=localhost` ;
4. build le CLI et lance le scénario vitest de `cli/test-e2e/` avec `KANBAI_URL` / `KANBAI_TOKEN` ;
5. nettoie toujours (serveur, base, dossiers de stockage).

Scénario minimal, en appelant le binaire buildé (`node cli/dist/bin.js`) en sous-processus :
`task prepare` → `task create` avec DoD Markdown + image locale → `task get` (Markdown rendu, pièce jointe listée) → `attachment get -o` (fichier identique octet pour octet) → `tasks available` → `task start` → `comment add` avec un fichier → `task finish` ; plus un refus métier (code 1), un mauvais jeton (code 3) et un `--json` parsé.

## Environnement

PHP n'est disponible que via PowerShell (voir `tasks/README.md`, « Environnement ») ; dans un worktree neuf, copier `.env.local` / `.env.test.local` depuis un worktree existant puis `composer install`.

## DoD

- `pwsh bin/cli-e2e.ps1` passe de bout en bout et nettoie derrière lui, y compris en cas d'échec.
- `cd cli && npm test && npm run type-check` passent.
