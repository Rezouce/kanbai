# TASK 059 — Concevoir et implémenter le serveur MCP

Phase G — MCP. Dépend de : phases A à E (services métier existants).

## Description

Créer un serveur MCP permettant à des agents IA d'interagir avec l'application.

L'agent agit toujours au nom d'un développeur identifié par son jeton MCP personnel.

Le serveur MCP doit exposer uniquement les opérations nécessaires à la prise en charge autonome des tâches.

## DoD
- Le serveur MCP est déployable sur le réseau interne.
- Les outils sont documentés.
- Chaque requête authentifiée est associée à un développeur.
- Les règles métier du backend sont réutilisées.
- Le MCP ne contourne aucune validation métier.
- Un jeton invalide ou révoqué est refusé.
- Un compte désactivé ne peut plus utiliser le MCP.

## Points d'attention

- Bundle prévu : `symfony/mcp-bundle` (même kernel que l'API), à installer via `composer require`. Voir `src/Mcp/README.md` et `docs/architecture.md` : les outils MCP sont des adaptateurs fins vers les services de `src/Service`, sans accès direct aux repositories.

## Contexte du projet

- Specs complètes : `Kanbai.md` (§14 « Règles transverses » s'applique à toutes les tasks). Avancement : `PROGRESS.md` (tenu par l'orchestrateur uniquement, ne pas le modifier).
- Backend Symfony 8.1 / PHP 8.4 / Doctrine ORM 3 / PostgreSQL 16 ; API JSON sous `/api`. Frontend SPA Vue 3 + TypeScript + Vite dans `frontend/` (tests Vitest). Respecter `AGENTS.md`.
- Session + `json_login` ; pas de CSRF (SameSite=lax + JSON).
- Couches : `src/Entity`, `src/Domain` (règles), `src/Service` (services applicatifs réutilisés par l'API et le MCP), `src/Controller/Api` (contrôleurs fins), `src/Dto`. Ne jamais dupliquer une règle métier déjà centralisée.

## Conventions

- Processus : écrire d'abord les tests (commit), puis implémenter sans modifier les tests (commit). Si un test paraît faux, le signaler plutôt que le corriger soi-même.
- Tests : `pwsh bin/test.ps1 -Token _<id> [args phpunit]` (base, cache et stockage isolés), nettoyage `pwsh bin/test.ps1 -Token _<id> -Drop`. Frontend : `npm test` dans `frontend/`.
- Dates : `#[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]`, createdAt/updatedAt via constructeur + `#[ORM\PreUpdate]`.
- Story points : `?float` (type DBAL `RoundTripFloatType`).
- Services récupérés dans les tests via `static::getContainer()` : alias public `test.<FQCN>` sous `when@test` dans `config/services.yaml`.
- Migrations : `bin/console make:migration` (diff global) → un seul agent à la fois ; toujours construire la base par migrations (index écrits à la main invisibles pour Doctrine).
- Ordre des verrous : lignes d'équipe d'abord (id croissant, `TeamRepository::lockByIds()`), puis tâche, puis types (FOR UPDATE / FOR SHARE).
- Réponses JSON : `TaskViewFactory` (tâches, variante batch), `DeveloperViewFactory`, `AttachmentViewFactory`.
- Assignations : toujours via `TaskAssignments` ; reset des approvals : `ApprovalReset` ; Ready for work : `ReadyForWork`.
- `git add` uniquement sur des chemins explicites (d'autres agents travaillent dans le même checkout). Messages de commit : `TASK NNN: ...`.
