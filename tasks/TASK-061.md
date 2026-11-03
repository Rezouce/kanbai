# TASK 061 — Implémenter l'endpoint de préparation à la création

Phase G — MCP. Dépend de : 059, 060, 020, 022.

## Description

Exposer un endpoint retournant les données nécessaires à la création d'une tâche.

Il doit renvoyer :
- tous les projets actifs ;
- toutes les équipes auxquelles appartient le développeur authentifié ;
- pour chaque équipe, les types associés.

Les règles détaillées type/équipe ne sont pas nécessaires dans cette réponse.

## DoD
- Un seul endpoint retourne toutes les informations.
- Les projets actifs sont retournés avec leurs IDs et noms.
- Les équipes du développeur sont retournées avec leurs IDs et noms.
- Chaque équipe contient la liste de ses types associés.
- Les types possèdent des IDs et noms.
- Les équipes dont le développeur n'est pas membre ne sont pas retournées.
- Les projets ne sont pas filtrés par équipe.
- Les données sont suffisantes pour préparer une création de tâche sans autre requête de catalogue.

## Points d'attention

- Projets actifs : service de 020 ; équipes du développeur : `TeamRepository::findByMember()` ; types associés : `TeamTaskType` (022).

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
