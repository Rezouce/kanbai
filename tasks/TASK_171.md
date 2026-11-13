# TASK 171 — Traduire et formater les écrans de sprint et d'historique

**Origine** : Kanbai.md TASK 052 et 055, TASK 056 (« Chaque sprint conserve les story points initiaux et révisés »), TASK 058 (« Le rendu est lisible dans un navigateur desktop »), TASK 071 (« Les messages d'erreur sont explicites »), §15 (« Les dates des événements doivent être conservées […] sous forme UTC avec conversion d'affichage »). Décision TASK 112 (traduction des écrans de sprint). Audit du 2026-11-13.

**Priorité** : mineure.

**Dépend de** : aucune. À coordonner avec la TASK 145, qui traduit les violations de clôture.

## Constat

### Page de clôture

- Statut affiché en code brut (`in_progress`) : `frontend/src/components/sprint/SprintClosingPreparation.vue:99`.
- Violations serveur affichées en code brut : `frontend/src/views/BacklogView.vue:700-702`.

### Sprint clôturé (`frontend/src/components/sprint/ClosedSprintView.vue`)

- Statuts en code brut et dates en ISO brut (ligne 39).
- Commentaire de clôture sans auteur ni date (lignes 47-60).
- Ni le statut attendu ni le type à l'entrée ne sont affichés (pour le type, voir TASK 168).

### Historique de tâche (`frontend/src/components/task/TaskHistory.vue:27-67`)

- Entièrement en anglais : la TASK 112 n'a pas été appliquée ici.
- Seuls les totaux initial et révisé sont affichés. Les points prévus, réalisés et restants manquent.

### Autres écrans

- Dates de blocage et de déblocage en ISO UTC brut : `TaskDetail.vue:146-148`.
- Dates du sprint en ISO brut dans le rapport de réunion : `frontend/src/components/sprint/MeetingReportView.vue:39`.

## Travail attendu

1. Créer un utilitaire unique de libellés (statuts, statut attendu, violations) et de formatage de date en heure locale (`Intl.DateTimeFormat('fr-FR')`). Vérifier d'abord si un tel utilitaire existe déjà (`frenchLabels.spec.ts` laisse penser que oui).
2. L'appliquer à tous les écrans cités.
3. Dans `TaskHistory.vue` :
   - traduire tout le texte ;
   - ajouter, pour chaque participation : points prévus, réalisés, restants, statut attendu, type à l'entrée.
4. Dans `ClosedSprintView.vue` :
   - afficher le statut attendu ;
   - afficher l'auteur et la date du commentaire de clôture.

## DoD

- [ ] Aucun code brut (`in_progress`, `comment_required`, `not_planned`…) ni date ISO n'est visible dans les écrans cités. Vérifier par des tests Vitest, en adaptant les specs existantes.
- [ ] L'historique de tâche affiche, pour chaque sprint, prévus, réalisés, restants, total initial et total révisé.
