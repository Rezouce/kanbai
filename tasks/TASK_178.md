# TASK 178 — Clôture : comparaison flottante et tâches sans story points initiaux

**Origine** : Kanbai.md :
- TASK 052 : « Les tâches sans story points initiaux suivent les mêmes règles de saisie des valeurs réalisées et restantes » ;
- TASK 053 ;
- §15 : « Le format exact des story points doit permettre […] les valeurs décimales ».

Audit du 2026-11-13.

**Priorité** : mineure.

**Dépend de** : TASK 145, qui touche les mêmes fichiers ; à faire après elle ou par le même agent.

## Constat

1. **Comparaison stricte de flottants.**
   - `SprintClosingRule::storyPointsModified()` compare des flottants avec `!==` (`src/Domain/Sprint/SprintClosingRule.php:61`). La copie client fait de même (`frontend/src/components/sprint/closingEntry.ts:57`).
   - Exemple : 0,1 réalisé + 0,2 restant, pour un total initial de 0,3, est vu comme une modification. Un commentaire est alors exigé sans changement réel.
2. **Tâche sans story points initiaux.**
   - Un total initial absent compte pour 0 (`SprintClosingRule.php:60-62`).
   - Une tâche non Done doit avoir des restants strictement positifs, donc son total révisé est toujours différent de 0.
   - Le commentaire est donc toujours exigé pour ces tâches. C'est défendable (« toute modification »), mais ce n'est pas tranché.

## Travail attendu

1. Comparer les story points avec une tolérance, par exemple `abs(a - b) < 1e-9`, ou après arrondi à un nombre fixe de décimales. Le faire dans une fonction unique de `src/Domain/Task/StoryPoints.php` (vérifier ce qui existe) et l'utiliser partout où l'on compare des story points. Le stockage passe par `RoundTripFloatType` (TASK 028).
2. Décider si saisir des story points pour une tâche qui n'en avait pas compte comme une modification. Par défaut : oui, un commentaire est exigé. Consigner la décision dans §15.

## DoD

- [ ] Test unitaire : 0,1 + 0,2 pour un initial de 0,3 n'est pas une modification.
- [ ] Test unitaire couvrant la décision prise pour un initial absent.
- [ ] Décision consignée dans §15.
