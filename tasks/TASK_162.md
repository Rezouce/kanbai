# TASK 162 — Consigner les écarts entre la spec et les décisions TASK 121 et 127

**Origine** :
- Kanbai.md TASK 045 : exemple « Cliquer sur la tâche 6 sélectionne uniquement les tâches 1, 2 et 3 », lignes ~944-952.
- Kanbai.md TASK 018 : « Une équipe peut être archivée uniquement si elle a déjà eu au moins un sprint associé ».
- Décisions TASK 121 et TASK 127.

Audit du 2026-11-13.

**Priorité** : mineure. Le code et la spec se contredisent ; il s'agit de documentation et de messages, pas d'un changement de comportement.

**Dépend de** : validation du responsable produit.

## Constat

### 1. TASK 121 — borne non Ready

- Un clic sur une tâche non Ready pour définir la borne est refusé :
  - côté serveur : 422, `src/Domain/Sprint/SprintSelectionBound.php:28-30` ;
  - côté client : message d'erreur et aucune sélection, `frontend/src/components/sprint/SprintTaskSelection.vue:36-41`.
- L'exemple de la spec (clic sur 6 → 1, 2, 3) n'est donc plus respecté.
- La décision n'est pas consignée dans `Kanbai.md` §15.

### 2. TASK 127 — archivage et suppression d'équipe

- La décision est actée en §15 : une équipe sans sprint mais avec des tâches est archivable (`src/Service/Team/TeamManagement.php:151`, `src/Dto/TeamManagementView.php:28`). Elle contredit la DoD 018 sans que la DoD ait été annotée.
- Plusieurs textes restent incohérents avec cette décision :
  - le message de `TeamNeverHadSprintException` (« never had a sprint and cannot be archived ») ignore le cas des tâches ;
  - `docs/api.md:324` et le docblock de `src/Controller/Api/TeamController.php:115` disent « 409 when the team never had a sprint » ;
  - `PROGRESS.md:232` dit « non supprimable ni archivable », ce qui est faux (correction en TASK 180).

## Travail attendu

1. Ajouter dans `Kanbai.md` §15 une entrée pour la TASK 121, au format des entrées existantes, et une note sous l'exemple de la TASK 045 qui renvoie vers §15.
2. Ajouter sous la DoD de la TASK 018 une note qui renvoie vers la décision TASK 127 (sur le modèle de la note TASK 129 sous la TASK 025).
3. Corriger le message de `TeamNeverHadSprintException`, `docs/api.md` et le docblock du contrôleur : refus seulement si l'équipe n'a ni sprint ni tâche.

## DoD

- [ ] `Kanbai.md` ne contient plus de contradiction non annotée sur ces deux points.
- [ ] Messages et documentation alignés sur le comportement ; les tests qui assertent le message sont mis à jour.
