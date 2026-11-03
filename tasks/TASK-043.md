# TASK 043 — Appliquer les restrictions des tâches bloquées

Phase D — Kanban et blocages. Dépend de : 041, 042, 031 (verrou sprint actif), 030 (commentaires).

## Description

Tant qu'une tâche est bloquée, seule l'action de déblocage est autorisée parmi les actions de gestion du statut et des assignations.

Les commentaires classiques et pièces jointes via commentaires restent autorisés.

## DoD
- Le statut ne peut pas être modifié.
- Les assignés ne peuvent pas être modifiés.
- Le déblocage reste possible selon les règles prévues.
- Les commentaires classiques restent autorisés.
- Les pièces jointes ajoutées via un commentaire restent autorisées.
- Le DoD, la description et les autres données de la tâche restent verrouillés selon les règles de sprint.
- Le blocage persiste après clôture du sprint.
- Les restrictions persistent dans le backlog et les sprints suivants jusqu'au déblocage.

## Points d'attention

- Index unique partiel sur les blocages actifs (010) : flusher entre déblocage et reblocage.
- Verrou sprint actif déjà en place pour l'édition (031 : 409 si changement effectif). Point ouvert de 031 à trancher/signaler : les pièces jointes ajoutées directement ne sont pas verrouillées en sprint actif.
- Commentaires (030) et pièces jointes de commentaires doivent rester autorisés sur une tâche bloquée.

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
