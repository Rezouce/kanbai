# TASK 158 — Adapter les options de filtres à chaque vue

**Origine** : Kanbai.md TASK 057 et TASK 058. Points 6, 8 et 9 de la revue du 2026-11-13.

**Priorité** : mineure.

**Dépend de** : TASK 157 (même code). À coordonner avec TASK 168 (filtre type).

## Constat

### Options globales, et non propres à la vue

Les choix proposés sont des listes globales (`frontend/src/components/task/useTaskFilterOptions.ts:24-27`) : projets actifs, types non supprimés, tous les développeurs, toutes les équipes actives. Conséquences :
- Sur les sprints clôturés, impossible de filtrer sur un projet archivé ou un type supprimé, alors qu'ils figurent dans les lignes.
- Un filtre restauré depuis `sessionStorage` (TASK 139) dont l'ID n'existe plus reste actif, sans case visible pour le décocher. Seul « Réinitialiser » le retire.

### Statut « Done » sur le backlog

Filtrer sur le statut Done sans cocher « Afficher les tâches terminées » donne une liste vide sans explication. `includeDone` prime sur le filtre de statut (`src/Repository/TaskRepository.php:279-282`).

### Vue réunion (`frontend/src/views/SprintMeetingView.vue`)

- Les filtres passent bien par la query de la route (`ClosedSprintsView.vue:81-87`), mais la vue ne les affiche pas. Un rapport filtré est indiscernable d'un rapport complet (`SprintMeetingView.vue:63-70`).
- Une query invalide (`?project=abc`) devient `NaN`, puis provoque un 422 (`SprintMeetingView.vue:27-33`).

## Travail attendu

1. Construire les options à partir des données de la vue, ou les compléter avec les valeurs présentes dans les lignes : projets archivés, types supprimés et comptes désactivés présents dans un sprint clos.
2. Afficher et rendre décochables les valeurs restaurées qui ne figurent plus dans les options.
3. Sur le backlog, quand le statut Done est coché, choisir l'une des deux solutions :
   - activer automatiquement « Afficher les tâches terminées » ;
   - afficher un message qui explique pourquoi la liste est vide.
4. Dans la vue réunion :
   - afficher la liste des filtres appliqués, avec un lien « voir sans filtre » ;
   - ignorer les valeurs non numériques de la query.

## DoD

- [ ] Test Vitest : sur un sprint clos contenant une tâche d'un projet archivé, ce projet est proposé dans le filtre.
- [ ] Test Vitest : un filtre restauré avec un ID inconnu reste visible et peut être retiré.
- [ ] Test Vitest : le statut Done coché sur le backlog affiche les tâches Done, ou un message explicatif.
- [ ] Test Vitest : la vue réunion affiche les filtres actifs, et `?project=abc` ne produit pas de 422.
