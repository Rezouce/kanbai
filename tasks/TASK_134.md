# TASK 134 — Valider la dissociation d'un type non associé

**Origine** : Kanbai.md, TASK 024 (la dissociation est refusée si aucune réaffectation n'est définie alors que des tâches utilisent le type ; le type de remplacement doit être associé à l'équipe). Audit du 2026-11-09.

**Priorité** : basse.

**Dépend de** : aucune.

## Constat

- `src/Controller/Api/TeamTaskTypeController.php:146-166` (`dissociate`) renvoie 204 sans valider le remplacement lorsque le type n'est pas associé à l'équipe.
- Un appel qui devrait être refusé (remplacement non associé, périmètre absent) est accepté silencieusement.

## Travail attendu

1. Appliquer la même validation que pour une dissociation réelle : périmètre obligatoire, remplacement obligatoire si des tâches utilisent le type, remplacement associé à l'équipe.
2. Si le type n'est pas associé, retourner 404 ou 409 explicite plutôt que 204.

## Définition de « terminé » (DoD)

- [ ] Dissocier un type non associé avec un remplacement invalide renvoie une erreur explicite (test Symfony).
- [ ] Dissocier un type non associé sans tâche renvoie une réponse cohérente documentée (test).
- [ ] Les dissociations valides restent inchangées (non-régression, `TeamTaskTypeDissociationTest`).
