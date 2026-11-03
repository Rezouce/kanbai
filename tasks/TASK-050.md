# TASK 050 — Implémenter le démarrage du sprint

Phase E — Sprints. Dépend de : 044 à 049, 011.

## Description

Créer et démarrer le sprint manuellement.

Le nom est automatiquement généré sous la forme `Sprint X - Nom de l'équipe`.

X est le numéro suivant dans la séquence de sprints de l'équipe.

## DoD
- Le démarrage est manuel.
- La date de début correspond exactement à l'heure de lancement.
- Le nom est généré automatiquement.
- Le numéro de sprint est incrémenté par équipe.
- Le nom n'est pas modifiable.
- Une équipe ne peut avoir qu'un sprint actif.
- Les tâches sélectionnées deviennent des occurrences du sprint.
- Le statut courant des tâches est conservé lors de l'entrée dans un sprint si elles ont déjà participé à un sprint.
- Les tâches n'ayant jamais participé à un sprint entrent en To do.
- Les données de planification initiale sont conservées dans les occurrences.

## Points d'attention

- Modèles `Sprint` / `SprintOccurrence` existants (011) : index unique partiel 1 sprint actif par équipe ; statut attendu calculé au démarrage via `ExpectedStatus::forPlanned` ; tâche en sprint non supprimable (FK RESTRICT).
- Refuser une équipe archivée (report de 018).
- Opération atomique (transaction + verrou sur l'équipe, `TeamRepository::lockByIds()`).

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
