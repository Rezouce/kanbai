# TASK 049 — Implémenter les validations avant démarrage

Phase E — Sprints. Dépend de : 023 (règles type/équipe), 037, 045, 046.

## Description

Avant de démarrer, vérifier les règles type/équipe de toutes les tâches sélectionnées.

Si des tâches sans story points sont présentes alors que les règles autorisent cette situation, afficher un avertissement et demander confirmation.

Si les story points sont obligatoires, une tâche sans valeur doit être exclue du démarrage.

## DoD
- Une tâche non Ready for work ne peut pas être démarrée dans un sprint.
- Les règles de story points obligatoires sont vérifiées.
- Une tâche sans story points mais autorisée par les règles peut être ajoutée.
- L'utilisateur est averti des tâches sans story points.
- Une confirmation est nécessaire pour continuer.
- Les tâches non autorisées ne peuvent pas être ajoutées malgré une confirmation.
- Les règles sont revérifiées au moment réel du démarrage.

## Points d'attention

- Règle « story points obligatoires » de `TeamTaskType` à appliquer à l'entrée en sprint (report de 023).
- Revérifier les règles au moment réel du démarrage, dans la transaction (verrous : équipes puis types).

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
