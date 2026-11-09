# TASK 138 — Supprimer les doublons de règles métier côté frontend

**Origine** : Kanbai.md, TASK 072 (règles métier centralisées : « le MCP et l'interface utilisent les mêmes services métier »), section 14 règle 25. Audit du 2026-11-09.

**Priorité** : moyenne.

**Dépend de** : TASK 111 et TASK 112 (mêmes composants).

## Constat

- `frontend/src/components/sprint/capacityWarning.ts` et `frontend/src/components/sprint/startValidation.ts` réimplémentent des règles (écart de capacité, validation de démarrage) qualifiées de « miroir » dans le code.
- Risque de divergence : une règle modifiée côté backend n'est pas répercutée côté frontend.

## Travail attendu

1. Faire renvoyer par l'API le résultat calculé (écart en pourcentage, violations de démarrage) et l'afficher tel quel.
2. Supprimer les fonctions de calcul côté frontend qui ne servent qu'à reproduire la règle ; garder seulement la mise en forme.
3. Les tests Vitest existants sont adaptés pour tester la mise en forme, pas la règle.

## Définition de « terminé » (DoD)

- [ ] `capacityWarning.ts` ne contient aucun calcul de règle métier (revue de code).
- [ ] `startValidation.ts` ne contient aucun calcul de règle métier (revue de code).
- [ ] L'API renvoie les valeurs calculées nécessaires (test Symfony).
- [ ] Les écrans affichent le même résultat qu'avant (tests Vitest).
- [ ] Aucune règle de capacité n'est codée à la fois en PHP et en TypeScript.
