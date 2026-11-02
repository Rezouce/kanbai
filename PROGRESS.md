# Kanbai — Suivi d'avancement

Specs : `Kanbai.md` (77 tasks, phases A à H). Ce fichier est tenu par l'orchestrateur uniquement.

## Décisions techniques

| Sujet | Choix |
|---|---|
| Backend | Symfony 8.1, PHP 8.4, Doctrine ORM 3 |
| Base | PostgreSQL 16 via le `compose.yaml` du projet (port hôte 5433) ; base de test suffixée `_test` |
| Frontend | SPA Vue 3 + TypeScript + Vite dans `frontend/`, tests Vitest ; Symfony = API JSON sous `/api` |
| MCP | `symfony/mcp-bundle` (même kernel que l'API) |
| IDs / dates | Entiers auto-générés ; `DateTimeImmutable` en UTC |

## Processus

Pour chaque task : un subagent écrit les tests (commit), puis un autre subagent implémente sans toucher aux tests (commit).
Si un test est faux, l'implémenteur remonte le problème et un subagent dédié corrige le test.
Au plus 3 subagents en parallèle, jamais sur les mêmes fichiers. Pause pour validation toutes les 2 tasks.

## Avancement

Légende : ⬜ à faire · 🧪 tests écrits · 🔧 implémentation en cours · ✅ terminé · ⚠️ bloqué

| Task | Titre | Tests | Impl. | Statut | Notes |
|---|---|---|---|---|---|
| 001 | Socle technique et architecture | | | ⬜ | |
| 002 | Modèle développeurs | | | ⬜ | |
| 003 | Modèle équipes et appartenances | | | ⬜ | |
| 004 | Modèle projets | | | ⬜ | |
| 005 | Modèle types de tâches | | | ⬜ | |
| 006 | Modèle tâches | | | ⬜ | |
| 007 | Modèle règles type/équipe | | | ⬜ | |
| 008 | Modèles commentaires et pièces jointes | | | ⬜ | |
| 009 | Modèle approvals | | | ⬜ | |
| 010 | Modèle blocages | | | ⬜ | |
| 011 | Modèles sprints et occurrences | | | ⬜ | |
| 012–077 | Phases B à H | | | ⬜ | |

## Journal

- 2026-11-02 : initialisation du suivi, décisions techniques validées.
