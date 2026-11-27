# Fichiers de tâche

Ce dossier contient les tâches en attente. Une tâche est un fichier Markdown que l'on
confie à un agent (ou à un développeur). Il dit quoi changer, dans quels fichiers, et comment
vérifier que c'est fini.

Le dossier ne contient que ce README quand aucune tâche n'est ouverte. L'historique des tâches
terminées est dans `PROGRESS.md`, et le contenu des fichiers supprimés reste dans git
(`git log --diff-filter=D -- tasks`).

## Cycle de vie d'une tâche

1. Créer `tasks/<numéro>-<slug>.md` au format ci-dessous. Le numéro est le plus grand numéro
   de `PROGRESS.md` et des fichiers de `tasks/`, plus un.
2. Confier la tâche. Les tests sont écrits d'abord, puis le code qui les fait passer.
3. Faire vérifier la tâche par quelqu'un qui n'a pas écrit les tests : il relit la DoD, la
   confronte au code et aux tests, et lance les suites.
4. Une fois la tâche vérifiée, supprimer son fichier et ajouter sa ligne dans `PROGRESS.md`
   (numéro, titre, commits, statut, notes), dans le même commit.

## Format d'un fichier de tâche

```markdown
# TASK <numéro> — Titre court, à l'infinitif

Gravité : bloquant | majeur | mineur | évolution. Dépend de : <numéros> (ou « aucune »).

## Problème

Ce qui ne va pas aujourd'hui, avec le fichier et la ligne si on les connaît.
Pour une évolution : ce qui manque.

## Périmètre

Les fichiers que la tâche peut modifier. Ce qui est hors périmètre.

## Comportement attendu

Les règles, les codes HTTP, les messages, les cas limites.

## DoD

- Une liste de critères vérifiables, en plus de la DoD commune ci-dessous.
```

Une décision produit prise par défaut va dans `Kanbai.md` §15, au format des entrées existantes
(« règle par défaut, décision produit à valider »). Le fichier de tâche renvoie vers elle.

## À lire avant de commencer

- `AGENTS.md` : les conventions Symfony du projet.
- `Kanbai.md` : la DoD de la TASK d'origine, les règles transverses (§14) et les décisions
  déjà prises (§15).
- `docs/architecture.md` : le rôle de `src/Domain`, `src/Service`, `src/Controller/Api` et
  `src/Mcp`, et les règles de dépendance entre eux.
- `docs/api.md` et `docs/mcp.md` si la tâche touche un contrat d'API ou un outil MCP.
- `PROGRESS.md` : on ne le modifie qu'à la fin d'une tâche (étape 4 du cycle de vie).

## Préparer un worktree

Le `README.md` de la racine décrit l'installation complète. Dans un worktree neuf :

1. Copier `.env.local` et `.env.test.local` depuis le checkout principal. Ils ne sont pas
   versionnés. S'ils n'existent pas encore, les créer comme l'indique le `README.md` de la
   racine.
2. Lancer `composer install`, puis `npm ci` dans `frontend/` (et dans `cli/` si la tâche
   touche le CLI).
3. Utiliser la base PostgreSQL déjà démarrée, sur le port 5433. Un `docker compose up` lancé
   depuis un autre worktree crée un second conteneur sur le même port et échoue.

PHP doit charger l'extension `pdo_pgsql` pour les tests. Un `php -d extension=pdo_pgsql`
ne suffit pas : `RealConcurrentRequestsTest` lance des serveurs PHP dans des sous-processus, qui
ne reçoivent pas l'option. Deux solutions : l'activer dans le `php.ini`, ou définir
`PHP_INI_SCAN_DIR` vers un dossier qui contient un `.ini` avec `extension=pdo_pgsql`. Les
sous-processus héritent de la variable.

## Lancer les tests

- PHP, isolé des autres agents : `pwsh bin/test.ps1 -Token _<id> [chemin]`. Le script crée et
  migre la base `app_test_<id>`. Nettoyage : `pwsh bin/test.ps1 -Token _<id> -Drop`. La suite
  complète prend 6 à 7 minutes.
- Frontend : `cd frontend`, puis `npm test` et `npm run type-check`.
- CLI : `cd cli`, puis `npm test` et `npm run type-check`.
- Parcours de bout en bout, si la tâche change un parcours : `cd frontend; npm run e2e`.

Une seule personne à la fois génère ou applique des migrations : `make:migration` compare les
entités à la base de dev partagée `app`. Migrer cette base avant de générer une migration.

## DoD commune

En plus de la DoD propre à la tâche :

- Un test exerce le comportement comme le fait un appelant : une requête HTTP, un appel d'outil
  MCP ou le montage du composant Vue. Il échoue avant la correction et passe après.
- Les suites PHP, frontend et CLI sont vertes, sans avertissement PHP
  (`phpunit.dist.xml` échoue sur les warnings, les notices et les dépréciations).
- `docs/api.md` et `docs/mcp.md` sont à jour si un contrat change. `ApiDocumentationTest` et
  `McpToolsDocumentationTest` le vérifient.
- Toute décision produit prise par défaut est consignée dans `Kanbai.md` §15.

## Travailler en parallèle

Deux tâches qui modifient les mêmes fichiers ne partent pas en même temps. Le fichier de tâche
liste ses fichiers dans « Périmètre » : comparer ces listes avant de lancer plusieurs agents.
Chaque agent utilise son propre token de test (`-Token _a1`, `-Token _a2`...) et le garde pour
toute la session.
