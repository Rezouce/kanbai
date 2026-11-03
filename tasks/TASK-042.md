# TASK 042 — Implémenter le déblocage des tâches

Phase D — Kanban et blocages. Dépend de : 010, 033 (assignations), 037 (Ready for work), 041.

## Description

Seul un assigné peut débloquer une tâche.

Si l'utilisateur n'est pas assigné, afficher un prompt proposant :
- s'assigner ;
- remplacer l'assigné actuel ;
- annuler.

Si plusieurs assignés existent, le remplacement ne concerne que le premier assigné.

## DoD
- Un assigné peut débloquer une tâche.
- Un utilisateur non assigné ne peut pas la débloquer directement.
- Le prompt propose les trois options.
- L'utilisateur peut s'assigner pour débloquer.
- L'utilisateur peut remplacer le premier assigné pour débloquer.
- Si le seul assigné est désactivé, un autre développeur peut prendre sa place.
- Le remplacement ne supprime pas les autres assignés.
- L'historique du déblocage conserve auteur et horodatage.
- La tâche retrouve automatiquement son statut antérieur au blocage.
- Ready for work est recalculé après déblocage.

## Points d'attention

- **Les tests sont déjà écrits (commit f7b2cee) : il reste uniquement l'implémentation.** Ne pas modifier les tests ; si un test semble faux, le signaler au lieu de le changer.
- Tests à faire passer : `tests/Functional/TaskUnblocking/TaskUnblockingApiTest.php`, `tests/Integration/TaskUnblocking/TaskUnblockingTest.php`.
- Assignations : toujours via `TaskAssignments` (verrou sur la tâche). Attention : unassign + re-assign dans le même flush viole l'unicité de `TaskAssignment` (006).
- Index unique partiel sur les blocages actifs : flusher entre déblocage et reblocage.
- Le prompt (s'assigner / remplacer / annuler) est côté frontend ; le backend doit accepter l'option choisie et refuser le déblocage direct par un non-assigné.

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
