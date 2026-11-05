# TASK 083 — Écrans de gestion des projets et autocomplétion

**Origine** : Kanbai.md, TASK 020 (gestion des projets).

**Dépend de** : TASK 079 (routage).

## Constat

- Le backend (création, renommage, URL, archivage, réactivation, suppression si sans tâche, recherche `?q=`) est en place.
- Aucun écran « Projets » : la section n'est pas rendue (`frontend/src/App.vue:111-121`).
- Aucune autocomplétion de nom de projet dans l'interface. La spec demande qu'elle propose les projets existants et que la saisie d'un nouveau nom crée un projet (TASK 020, 026).

## Travail attendu

1. Liste des projets (actifs et archivés), avec actions créer, renommer, modifier l'URL, archiver, réactiver, supprimer (si sans tâche).
2. Composant d'autocomplétion réutilisable (appelle `?q=`), utilisé dans le formulaire de création de tâche (TASK 085). Une saisie sans correspondance crée un nouveau projet au moment de la validation.
3. Les projets archivés ne sont pas proposés dans l'autocomplétion de création de tâche.
4. Point à vérifier : `src/Entity/Project.php:37` utilise `Assert\Url(requireTld: true)`, ce qui refuse les URL intranet sans domaine de premier niveau (ex. `http://gitlab/`). La spec ne fixe pas ce format. Trancher avec l'équipe ; si les URL intranet sont légitimes, assouplir la contrainte.

## Définition de « terminé » (DoD)

- [ ] Tout développeur peut créer, renommer, modifier l'URL, archiver et réactiver un projet depuis l'interface.
- [ ] Un projet associé à des tâches ne peut pas être supprimé ; un projet sans tâche peut l'être.
- [ ] La saisie d'un nom propose les projets existants en autocomplétion.
- [ ] Un nom inconnu crée un nouveau projet.
- [ ] Les projets archivés ne sont pas proposés pour les nouvelles tâches.
- [ ] Tests Vitest sur l'autocomplétion et tests fonctionnels sur la gestion des projets.
