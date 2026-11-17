# TASK 189 — Défauts relevés en déroulant les parcours dans un navigateur

**Origine** : audit complémentaire TASK 182 du 2026-11-17, parcours réels (création d'équipe, de type et de tâche, approbations, démarrage de sprint, statut, blocage et déblocage, clôture) sur une base de test isolée. Kanbai.md TASK 039 et 057 (confirmations), TASK 069 (« L'équipe sélectionnée est visible »).

**Priorité** : mineure.

**Dépend de** : aucune.

## Constat

1. **La confirmation de déblocage ne nomme pas la tâche**
   - Le dialogue affiche « La tâche « cette tâche » sera débloquée. » au lieu du titre.
   - Cause : `frontend/src/components/task/UnblockTaskAction.vue` appelle `consequencesOf('unblock')` sans `taskTitle`. `BlockTaskAction` transmet bien le titre.
   - Lieux touchés : Kanban (menu « Débloquer ») et détail de tâche.
2. **Le sélecteur d'équipe de l'en-tête n'est pas rafraîchi**
   - Quand un développeur crée une équipe ou s'y ajoute depuis l'écran des équipes, le sélecteur de `App.vue` reste sur « Aucune équipe » sans proposer la nouvelle équipe, jusqu'au rechargement de la page.
   - Cause : `loadSession()` ne charge les équipes qu'au montage et à la connexion.
   - Le même problème est probable pour un renommage, un archivage ou une réactivation.
3. **Confirmations de démarrage et de clôture sans texte**
   - Après le démarrage ou la clôture d'un sprint, `BacklogView.vue` (vers les lignes 863 et 866) affiche seulement le nom du sprint, par exemple « Sprint 1 - Alpha ».
   - Rien n'indique s'il vient de démarrer ou d'être clôturé.
4. **Titre en double** : l'écran des projets affiche « Projets » deux fois, en `h2` (titre de section de `App.vue`) puis en `h1` (`ProjectsView.vue`).

## Travail attendu

- Point 1 : transmettre le titre de la tâche à `UnblockTaskAction` (prop `taskTitle`) et à `consequencesOf`.
- Point 2 : recharger la liste des équipes de l'en-tête après toute création, modification, archivage ou réactivation d'équipe, et après tout changement de membres. Exemple : un événement ou un état partagé, fourni comme `SELECTED_TEAM_ID_KEY`.
- Point 3 : afficher « Sprint « X » démarré » et « Sprint « X » clôturé ».
- Point 4 : supprimer le titre en double.

## DoD

- [ ] Tests Vitest :
  - titre de la tâche dans la confirmation de déblocage, depuis le Kanban et depuis le détail ;
  - l'équipe créée apparaît dans le sélecteur de l'en-tête sans rechargement ;
  - textes de confirmation de démarrage et de clôture.
