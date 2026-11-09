# TASK 139 — Décider de la persistance des filtres entre rechargements

**Origine** : Kanbai.md, TASK 057 (chaque vue conserve son propre état de filtre). Audit du 2026-11-09. **Décision produit requise**.

**Priorité** : basse.

**Dépend de** : aucune.

## Constat

- `frontend/src/api/taskFilters.ts:76-89` garde l'état des filtres en mémoire (`:89`) : il est perdu au rechargement de la page.
- La spec dit « chaque vue conserve son propre état de filtre », sans préciser la durée de conservation.

## Travail attendu

1. Proposer : état conservé pendant la session de navigation (en mémoire, comportement actuel) ET restauré au rechargement via `sessionStorage` (par vue). Ne pas utiliser `localStorage` pour un état métier.
2. Si le produit valide le comportement actuel, documenter la décision dans `Kanbai.md` §15 et ne rien changer d'autre.

## Définition de « terminé » (DoD)

- [ ] La décision est consignée dans `Kanbai.md` §15.
- [ ] Si la persistance session est retenue : le filtre d'une vue est restauré après rechargement, et les vues restent indépendantes (test Vitest).
- [ ] Les données et l'ordre du backlog ne sont pas modifiés par les filtres (non-régression).
