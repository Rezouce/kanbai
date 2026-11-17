# TASK 188 — Traduire les libellés et messages encore en anglais

**Origine** : Kanbai.md §14 (interface en français), TASK 171 et 176 (traductions déjà faites pour les sprints, l'historique et l'authentification). Audit complémentaire TASK 182 du 2026-11-17, relecture des vues et parcours dans un navigateur.

**Priorité** : mineure.

**Dépend de** : aucune.

## Constat

1. **Messages d'erreur du serveur affichés bruts, en anglais**
   - `BacklogView.vue` :
     - ajout au sprint, vers la ligne 100 ;
     - déplacement, vers les lignes 172 et 610 ;
     - démarrage, vers les lignes 536, 642, 665, 688 et 704 ;
     - clôture, vers les lignes 754, 771 et 806.
   - `KanbanView.vue` : vers les lignes 76 et 114.
   - Exemple : « Task "X" is in an active sprint: it is locked until the sprint is closed. »
   - L'ajout au sprint renvoie pourtant un code `violation` (`SprintTaskAdditionController`), que le frontend ignore.
   - Exception : le texte serveur affiché après le titre pour la sélection relève d'une décision §15 (TASK 175).
2. **Écran de détail d'une tâche** (`TaskDetail.vue` et ses composants)
   - Les intitulés sont en anglais : « Status », « Project », « Team », « Type », « Story points », « Description », « Definition of done », « Assignees », « Approvals », « Blockages », « Attachments », « Actions ».
   - Les boutons aussi : « Edit », « Change team ».
   - Ils sont mêlés à des libellés français : « Commentaires », « M'assigner », « Approuver », « Supprimer », « Blocages ».
3. **Badges des cartes du Kanban, de la sélection de sprint et du backlog** : « Ready for work » et « Blocked ».
4. **Barre d'outils du texte riche** (`RichTextEditor.vue`)
   - Infobulles en anglais : « Bold », « Italic », « Underline », « Strikethrough », « Inline code », « Link », « Heading », « Subheading », « Bullet list », « Numbered list », « Quote », « Code block », « Horizontal rule », « Insert image », « Attach file ».
   - Boutons en anglais : « Link », « • List », « Image », « File ».
5. **Pied de page de toutes les pages** (`App.vue`) : « API ok / Database ok ».

Les noms de statut (« To do », « In progress », « Done ») sont ceux de la spécification et restent en anglais.

## Travail attendu

- Point 1 : ajouter une table de libellés français indexée par code (`violation`, ou des codes d'erreur à exposer côté API), avec le message serveur en repli.
- Points 2 à 5 : traduire les libellés, en réutilisant `frontend/src/components/display/frenchDisplay.ts`.

## DoD

- [ ] Tests Vitest :
  - libellés français du détail de tâche, des badges et de la barre d'outils ;
  - message d'erreur traduit pour au moins un refus par vue : ajout au sprint, démarrage, clôture, changement de statut.
