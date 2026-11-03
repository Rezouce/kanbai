# TASK 052 — Implémenter la clôture du sprint : préparation

Phase E — Sprints. Dépend de : 050, 011 (occurrences).

## Description

Au premier clic sur Terminer sprint, afficher une page de clôture listant uniquement les tâches du sprint.

Pour chaque tâche afficher :
- titre ;
- assignés ;
- statut actuel ;
- story points prévus ;
- total story points initial.

Permettre de renseigner :
- story points réalisés ;
- story points restants révisés.

## DoD
- La page n'affiche que les tâches du sprint.
- Les valeurs initiales sont visibles.
- Les story points réalisés sont obligatoires pour toutes les tâches.
- La valeur 0 est autorisée pour les story points réalisés.
- Les story points réalisés peuvent dépasser le total initial.
- Les story points restants révisés sont obligatoires si la tâche n'est pas Done.
- Les story points restants doivent être strictement supérieurs à 0 si la tâche n'est pas Done.
- Les story points restants doivent être égaux à 0 si la tâche est Done.
- Les story points restants peuvent dépasser le total initial.
- Le total révisé est calculé comme la somme des story points réalisés et restants.
- Les tâches sans story points initiaux suivent les mêmes règles de saisie des valeurs réalisées et restantes.

## Points d'attention

- `SprintOccurrence::recordClosing()` existe (011) mais sans validation : les règles de cette task sont à implémenter dans un service.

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
