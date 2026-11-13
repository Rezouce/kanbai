# TASK 157 — Donner un sens au filtre « équipe »

**Origine** : Kanbai.md TASK 057 (filtres combinables sur projet, type, assigné, équipe, statut). Décision TASK 124 (« Écart : filtre d'équipe sur le sprint, à revoir », `PROGRESS.md`). Audit du 2026-11-13.

**Priorité** : majeure. La DoD est couverte formellement, mais le filtre n'apporte aucune valeur fonctionnelle.

**Dépend de** : décision produit. À coordonner avec TASK 150 et 158 (mêmes fichiers de filtres).

## Constat

Chacune des trois vues filtrables est déjà limitée à une seule équipe :
- **Backlog** : la requête combine `task.team = :team AND task.team IN (:teams)` (`src/Repository/TaskRepository.php:249-251, 273`).
- **Kanban** : il affiche les tâches du sprint actif de l'équipe.
- **Sprints clôturés et rapport de réunion** : le filtre compare l'équipe du sprint lui-même (`src/Service/Sprint/ClosedSprintConsultation.php:86-88`).

Pourtant, la barre de filtres propose toutes les équipes actives (`frontend/src/components/task/useTaskFilterOptions.ts:27`, `TaskFilterBar.vue:37`). Résultat :
- cocher l'équipe courante ne change rien ;
- cocher une autre équipe vide la liste.

## Décision à prendre

Options :
- **(a)** Retirer le filtre « équipe » des vues limitées à une équipe et le réserver à une future vue transverse. Ce choix contredit la DoD 057, qui cite l'équipe : il faut le consigner.
- **(b)** Donner au filtre le sens « équipe actuelle de la tâche » sur les sprints clôturés. Une tâche a pu changer d'équipe après le sprint (TASK 032), donc ce filtre devient utile pour retrouver les tâches parties ailleurs.
- **(c)** Créer une vue Kanban ou backlog multi-équipes.

Par défaut : (b) sur les sprints clôturés et le rapport de réunion, et masquage du filtre sur le backlog et le Kanban. Consigner le choix dans `Kanbai.md` §15.

## Travail attendu

1. Appliquer la décision côté requêtes : `TaskRepository` et `ClosedSprintConsultation`.
2. Côté barre de filtres, ne proposer le filtre que là où il a un sens, avec les seules valeurs utiles. Par exemple, sur un sprint clos : les équipes courantes des tâches du sprint, archivées comprises.
3. Mettre à jour `docs/api.md` (paramètre `team`).

## DoD

- [ ] Test fonctionnel : sur un sprint clos dont une tâche a changé d'équipe, le filtre `team` retrouve cette tâche (si l'option (b) est retenue).
- [ ] Test Vitest : le filtre n'est pas affiché sur les vues où il est sans effet.
- [ ] La décision est consignée dans `Kanbai.md` §15.
