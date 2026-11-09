# TASK 140 — Compléter la documentation MCP interne

**Origine** : Kanbai.md, TASK 068 (outils MCP documentés), 077 (documentation des outils MCP). Audit du 2026-11-09.

**Priorité** : basse.

**Dépend de** : TASK 105 (outil `get_attachment` et pièces jointes MCP).

## Constat

- `get_attachment` est absent de `src/Mcp/README.md`, présent dans `docs/mcp.md`.
- Les deux documents doivent décrire les mêmes outils.

## Travail attendu

1. Ajouter `get_attachment` à `src/Mcp/README.md` avec les mêmes paramètres, réponses et erreurs que `docs/mcp.md`.
2. Ajouter un test ou un script de contrôle qui compare la liste des outils de `src/Mcp/*.php` avec les titres des deux documents.

## Définition de « terminé » (DoD)

- [ ] `src/Mcp/README.md` liste les 8 outils MCP (et les outils ajoutés depuis).
- [ ] Le test de contrôle échoue si un outil manque dans l'une des deux documentations.
- [ ] Les paramètres et erreurs sont identiques dans les deux documents.
