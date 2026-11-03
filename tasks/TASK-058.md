# TASK 058 — Implémenter l'affichage HTML de réunion manager

Phase F — Filtres et affichage. Dépend de : 055, 057.

## Description

Créer une vue HTML destinée à présenter un sprint lors d'une réunion manager.

Ce n'est pas un export PDF ou un document optimisé pour l'impression.

Le rendu doit refléter le sprint et les filtres actuellement sélectionnés.

Colonnes et informations :
- projet ;
- titre ;
- type ;
- assignés ;
- statut au début du sprint ;
- statut à la fin du sprint ;
- statut attendu ;
- commentaires pertinents ;
- story points prévus et totaux initiaux ;
- story points réalisés ;
- story points restants et total révisés.

## DoD
- La vue représente le sprint sélectionné.
- Les filtres actifs sont appliqués.
- Les colonnes demandées sont affichées.
- Le statut initial des tâches ajoutées en cours de sprint est Not planned.
- Le statut attendu est calculé au début du sprint :
  - In progress si les story points prévus sont inférieurs au total estimé ;
  - Done sinon.
- Le statut attendu des tâches ajoutées en cours de sprint est Not planned.
- Blocked n'est jamais un statut attendu.
- Un blocage ne modifie pas le statut attendu.
- Les commentaires de blocage pertinents sont visibles.
- Les commentaires de modification des story points à la clôture sont visibles.
- Les commentaires de suppression sont visibles si applicables.
- Les story points initiaux et révisés sont distingués.
- Le DoD n'est pas affiché.
- Le rendu est lisible dans un navigateur desktop.
- Aucun export PDF ou optimisation d'impression n'est requis.

## Points d'attention

- Statut attendu déjà calculé au démarrage (`ExpectedStatus::forPlanned`, 011).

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
