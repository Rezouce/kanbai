# TASK 082 — Écrans de gestion des équipes et des appartenances

**Origine** : Kanbai.md, TASK 018 (gestion des équipes) et TASK 019 (appartenances aux équipes).

**Dépend de** : TASK 079 (routage).

## Constat

- Le backend (`/api/teams`, `PUT/DELETE /api/teams/{id}/members/{devId}`, `GET /api/developers/{id}/teams`) est en place.
- Aucun écran « Équipes » : la section existe dans la navigation mais son contenu n'est pas rendu (`frontend/src/App.vue:111-121`).
- Aucune action de création, renommage, archivage, réactivation ni de gestion des membres.

## Travail attendu

1. Liste des équipes (actives et archivées, archivées visibles mais distinguées).
2. Création d'une équipe, renommage, archivage et réactivation. Le bouton « supprimer » n'apparaît que si l'API l'autorise (aucun sprint associé).
3. Fiche d'équipe : liste des membres, ajout d'un développeur, retrait d'un développeur. Tout développeur peut effectuer ces opérations.
4. Afficher les messages d'erreur métier (409 « équipe ayant des sprints » ou « tâches référencées »).

## Définition de « terminé » (DoD)

- [ ] Tout développeur peut créer une équipe et la renommer depuis l'interface.
- [ ] L'archivage est proposé uniquement si l'équipe a déjà eu un sprint ; la suppression uniquement si elle n'en a jamais eu.
- [ ] Une équipe archivée peut être réactivée.
- [ ] Un développeur peut être ajouté à une équipe et retiré d'une équipe depuis l'interface.
- [ ] Les erreurs métier sont affichées explicitement.
- [ ] Tests Vitest sur la gestion des équipes et tests fonctionnels sur les appartenances.

## Point à arbitrer

`src/Service/Team/TeamManagement.php:103-108` refuse aussi la suppression d'une équipe référencée par des tâches, même sans sprint. La spec ne le demande pas explicitement. Décider si ce garde-fou est conservé (et documenté) ou aligné sur la spec.
