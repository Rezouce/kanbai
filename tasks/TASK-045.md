# TASK 045 — Implémenter la sélection des tâches d'un sprint

Phase E — Sprints. Dépend de : 035, 036, 037.

## Description

Depuis le backlog complet de l'équipe, le développeur clique sur une tâche pour définir une borne de sélection.

Toutes les tâches éligibles précédentes sont sélectionnées jusqu'à la première tâche non Ready for work.

Exemple :
1. Ready
2. Ready
3. Ready
4. Not ready
5. Ready
6. Not ready

Cliquer sur la tâche 6 sélectionne uniquement les tâches 1, 2 et 3.

Les tâches Done sont exclues automatiquement.

## DoD
- La sélection se fait sur le backlog complet, sans filtres.
- Le clic sélectionne la tâche choisie et les tâches éligibles précédentes.
- La première tâche non Ready for work arrête la sélection.
- Aucune tâche après cette borne n'est sélectionnée.
- Les tâches Done sont exclues.
- Au moins une tâche doit être sélectionnée pour continuer.
- Le développeur peut réordonner le backlog avant sélection.

## Points d'attention

- Base : `Backlog::forTeam()` (035) et `ReadyForWork::evaluateMany()` (037).
- La règle « story points obligatoires » ne bloque pas la sélection, elle s'applique au démarrage (049).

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
