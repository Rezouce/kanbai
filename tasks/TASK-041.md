# TASK 041 — Implémenter le blocage des tâches

Phase D — Kanban et blocages. Dépend de : 010 (modèle blocage), 040.

## Description

Une tâche ne peut être bloquée que lorsqu'elle est dans un sprint actif et en statut To do ou In progress.

Le blocage exige un commentaire.

## DoD
- Une tâche Done ne peut pas être bloquée.
- Une tâche To do ou In progress dans un sprint actif peut être bloquée.
- Le commentaire de blocage est obligatoire.
- Le blocage n'est pas une colonne.
- Le blocage remplace visuellement le statut actuel.
- Le blocage empêche tout changement de colonne.
- Une tâche bloquée n'est jamais Ready for work.
- Le commentaire de blocage apparaît dans l'historique de la tâche, pas sur la carte Kanban.
- Tous les événements de blocage sont conservés.

## Points d'attention

- **Les tests sont déjà écrits (commit 9142d7b) : il reste uniquement l'implémentation.** Ne pas modifier les tests ; si un test semble faux, le signaler au lieu de le changer.
- Tests à faire passer : `tests/Functional/TaskBlocking/TaskBlockingApiTest.php`, `tests/Integration/TaskBlocking/TaskBlockingServiceTest.php`.
- Modèle `Blockage` existant (010) : index unique partiel (1 blocage actif par tâche). Débloquer puis rebloquer dans le même flush viole l'index → flusher entre les deux.
- `ReadyForWork::isReady()` / `evaluateMany()` doivent considérer la tâche bloquée comme non Ready.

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
