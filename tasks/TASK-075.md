# TASK 075 — Implémenter la gestion des erreurs et des conflits concurrents

Phase H — Interface et qualité. Dépend de : toutes les tasks métier précédentes.

## Description

Protéger les opérations métier contre les appels simultanés et les changements d'état concurrents.

Exemples :
- deux développeurs déplacent la même tâche ;
- deux agents tentent de prendre la même tâche ;
- deux utilisateurs démarrent simultanément un sprint pour la même équipe ;
- une règle type/équipe change pendant une opération de planification.

## DoD
- Les transitions concurrentes ne produisent pas de données incohérentes.
- Une tâche ne peut pas être prise simultanément par deux développeurs sans que le second appel soit rejeté ou traité selon l'état réel.
- Une équipe ne peut pas avoir deux sprints actifs.
- Les règles métier sont revérifiées au moment de l'écriture.
- Les erreurs de conflit sont retournées de manière explicite.
- Les opérations critiques utilisent des transactions ou un mécanisme équivalent.

## Points d'attention

- Points ouverts de 032 : déplacer une tâche archivée n'est pas refusé ; tâche supprimée pendant l'attente d'un verrou → 500 au lieu de 404.
- Ordre des verrous à respecter partout : équipes (id croissant) → tâche → types.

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
