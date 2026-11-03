# TASK 051 — Implémenter l'ajout de tâches à un sprint actif

Phase E — Sprints. Dépend de : 050, 037, 023.

## Description

Permettre d'ajouter une tâche Ready for work à un sprint déjà actif.

La tâche doit respecter les règles absolues du couple type/équipe, notamment approvals et story points obligatoires.

Les tâches ajoutées après le démarrage sont marquées Not planned.

## DoD
- Une tâche peut être ajoutée en cours de sprint uniquement si elle est Ready for work.
- Les règles type/équipe sont vérifiées au moment de l'ajout.
- Les story points sont obligatoires si la règle l'exige.
- Une tâche ajoutée en cours de sprint est marquée Not planned dans l'historique.
- Son statut courant est conservé si elle a déjà participé à un sprint.
- Une tâche n'ayant jamais participé à un sprint entre en To do.
- L'occurrence du sprint conserve l'indication Not planned.
- Une tâche bloquée ne peut pas être ajoutée.
- Le backlog reste conceptuellement intact.

## Points d'attention

- Appliquer la règle story points obligatoires et le seuil d'approvals du couple type/équipe (report de 023).
- Une tâche bloquée ne peut pas être ajoutée.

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
