# TASK 039 — Implémenter le Kanban par équipe et sprint actif

Phase D — Kanban et blocages. Dépend de : 035 (backlog, `Backlog::forTeam()`), 011 (modèle sprint/occurrences).

## Description

Créer un Kanban global filtrable, affichant un seul sprint actif à la fois, correspondant à l'équipe sélectionnée.

Colonnes fixes :
- To do ;
- In progress ;
- Done.

## DoD
- Le Kanban affiche les tâches du sprint actif de l'équipe sélectionnée.
- Toutes les tâches du sprint sont affichées, y compris Done.
- Les colonnes sont fixes.
- L'ordre des tâches reprend l'ordre du backlog.
- Il n'existe pas de drag-and-drop pour réordonner les tâches dans les colonnes.
- Le changement de statut est distinct du réordonnancement.
- Les filtres sont disponibles sur le Kanban.

## Points d'attention

- **Les tests sont déjà écrits (commit eeaa79c) : il reste uniquement l'implémentation.** Ne pas modifier les tests ; si un test semble faux, le signaler au lieu de le changer.
- Tests à faire passer : `tests/Functional/Kanban/TeamKanbanApiTest.php`, `frontend/src/api/kanban.spec.ts` (lire ces fichiers pour connaître les routes, formats JSON et noms attendus).
- Exclure les tâches archivées (`archived_at` non nul) (report de 034).
- Réutiliser `ReadyForWork::evaluateMany()` (batch) et `TaskViewFactory` comme `Backlog::forTeam()` (`src/Service/Task/Backlog.php`) ; ordre = `backlogPosition` ASC puis id.
- Équipe sélectionnée déjà persistée : `PUT /api/me/selected-team`, `GET /api/me/preferences` (035).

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
