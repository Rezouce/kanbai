# TASK 060 — Implémenter l'authentification MCP

Phase G — MCP. Dépend de : 059, 016 (jeton MCP dans les paramètres), 017 (désactivation).

## Description

Authentifier chaque agent avec le jeton personnel du développeur.

Le jeton est généré automatiquement à la création du compte, reste visible dans les paramètres et n'est pas révocable par le développeur dans l'interface.

La désactivation du compte invalide le jeton.

## DoD
- Le jeton est généré à la création du compte.
- Le jeton est visible dans les paramètres du développeur.
- Le jeton est transmis à chaque requête MCP.
- Le serveur identifie le développeur associé.
- Un jeton inconnu est refusé.
- Un jeton associé à un compte désactivé est refusé.
- La désactivation invalide immédiatement les accès MCP.
- Le MCP ne permet pas de changer l'identité du développeur transmis.

## Points d'attention

- Firewall stateless dédié au MCP (report de 012).
- Le jeton est déjà généré, chiffré (`MCP_TOKEN_ENCRYPTION_KEY`, 002) et exposé uniquement dans `GET /api/me/settings` (016). Ne jamais le journaliser.
- Comptes désactivés : `Developer` implémente `EquatableInterface`, `DeveloperUserChecker` existe (017).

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
