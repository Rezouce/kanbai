# TASK 040 — Implémenter les transitions de statut

Phase D — Kanban et blocages. Dépend de : 006 (tâche), 011 (sprint), 033 (assignations).

## Description

Permettre de déplacer les tâches entre To do, In progress et Done, en respectant les règles de blocage et d'assignation.

## DoD
- Une tâche To do peut passer en In progress.
- Une tâche In progress peut passer en To do.
- Une tâche In progress peut passer en Done.
- Une tâche Done d'un sprint actif peut revenir à In progress ou To do.
- Une tâche Done d'un sprint clôturé ne peut plus être réouverte.
- Lorsqu'un développeur passe une tâche To do en In progress sans assigné, il est automatiquement assigné.
- Le changement de statut est refusé si la tâche est bloquée.
- Les transitions sont contrôlées côté backend.

## Points d'attention

- **Les tests sont déjà écrits (commit 38a17cf) : il reste uniquement l'implémentation.** Ne pas modifier les tests ; si un test semble faux, le signaler au lieu de le changer.
- Tests à faire passer : `tests/Functional/StatusTransitions/StatusTransitionApiTest.php`, `tests/Integration/StatusTransitions/TaskStatusTransitionTest.php`.
- Auto-assignation : passer obligatoirement par `TaskAssignments` (`src/Service/Task/TaskAssignments.php`, verrou sur la tâche).
- Le service de transition sera réutilisé par le MCP (065/066) : le centraliser dans `src/Service`.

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
