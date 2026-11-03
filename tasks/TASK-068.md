# TASK 068 — Interdire les opérations MCP non autorisées

Phase G — MCP. Dépend de : 059 à 067.

## Description

Le MCP ne doit pas exposer d'opérations de modification générale des tâches.

Il ne doit pas permettre :
- la modification du titre ;
- la modification de la description ;
- la modification du DoD ;
- la modification des story points ;
- la modification du projet, de l'équipe ou du type ;
- la modification directe des assignés ;
- l'approbation ;
- le déblocage ;
- la suppression ;
- la clôture d'un sprint.

## DoD
- Aucun outil MCP ne permet ces opérations.
- Les outils disponibles sont limités aux fonctionnalités définies.
- Les contrôles sont effectués côté serveur.
- Un agent ne peut pas contourner ces restrictions en appelant directement une API interne.
- Le MCP ne permet pas de modifier l'identité associée au jeton.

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
