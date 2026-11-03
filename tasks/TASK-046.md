# TASK 046 — Implémenter l'étape de préparation du sprint

Phase E — Sprints. Dépend de : 045, 028 (story points).

## Description

Après sélection, afficher les tâches sélectionnées et permettre de saisir les story points prévisionnels par tâche.

Valeur initiale : story points totaux estimés de la tâche.

La valeur prévisionnelle ne peut pas dépasser le total estimé.

## DoD
- Chaque tâche sélectionnée est affichée.
- Les story points prévisionnels sont préremplis avec le total estimé.
- Une valeur vide est possible si les règles type/équipe autorisent l'absence de story points.
- Une valeur négative est refusée.
- Les valeurs prévisionnelles ne peuvent pas dépasser le total estimé.
- Le total prévisionnel du sprint est affiché.
- Le développeur peut revenir à la sélection du backlog.
- Les valeurs prévisionnelles déjà saisies sont conservées lors du retour.

## Points d'attention

- Story points : `?float`, ≥ 0, décimaux libres, type DBAL `RoundTripFloatType` (028).
- DTO JSON avec int/bool/float stricts : propriétés publiques mutables (sinon coercition silencieuse + dépréciation) (023).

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
