# TASK 062 — Implémenter la récupération d'une tâche par ID

Phase G — MCP. Dépend de : 059, 060, 026–030, 041/042.

## Description

Permettre à un agent de récupérer une tâche à partir de son ID.

La réponse contient toutes les données de la tâche et les informations complètes du projet associé.

## DoD
- La tâche est récupérable par ID.
- Le serveur vérifie que la tâche existe.
- Toutes les données de la tâche sont retournées.
- Le projet associé est retourné avec ses informations.
- Les commentaires sont inclus.
- L'historique des blocages est inclus.
- Les assignés et approvals sont inclus.
- Les pièces jointes et références de contenu riche sont accessibles.
- Le DoD est inclus.
- La récupération n'est pas limitée aux équipes du développeur.
- Une tâche supprimée physiquement ou inconnue ne peut pas être retournée.
- Les tâches archivées ne font pas partie du périmètre opérationnel MCP.

## Points d'attention

- Réutiliser `TaskViewFactory`, `AttachmentViewFactory`, les vues commentaires ; exclure les tâches archivées.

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
