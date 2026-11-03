# TASK 064 — Implémenter la création de tâches via MCP

Phase G — MCP. Dépend de : 059, 060, 026, 027, 029.

## Description

Permettre à un agent de créer une tâche dans le backlog.

Champs acceptés :
- titre ;
- description ;
- DoD ;
- ID du projet ;
- ID de l'équipe ;
- ID du type.

Ne pas accepter :
- story points ;
- assignés.

Le DoD est obligatoire et doit contenir un contenu libre non vide.

## DoD
- La tâche est créée uniquement dans le backlog.
- Le titre est obligatoire.
- Le projet est obligatoire et doit exister.
- L'équipe est obligatoire et doit être une équipe du développeur authentifié.
- Le type est obligatoire et doit être associé à l'équipe sélectionnée.
- Le serveur vérifie la cohérence des trois IDs.
- Le DoD est obligatoire et non vide.
- La description est facultative.
- Les story points ne peuvent pas être fournis par le MCP.
- Les assignés ne peuvent pas être fournis par le MCP.
- Le créateur de la tâche est le développeur associé au jeton.
- La tâche reçoit le statut To do.
- La tâche est placée en première position du backlog de l'équipe.
- Les règles d'approvals du couple type/équipe s'appliquent.
- Les capacités de contenu riche sont identiques à celles de l'interface.
- Images et fichiers peuvent être ajoutés avec les mêmes capacités techniques que l'interface.
- Aucune confirmation d'anonymisation n'est demandée au MCP.
- La tâche créée est retournée avec son ID.

## Points d'attention

- Réutiliser `TaskCreation` (026) et `RichTextValidator` (027).
- Pas de confirmation d'anonymisation côté MCP (l'API web exige `anonymized=1` pour les pièces jointes) : prévoir une méthode de service sans ce flag.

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
