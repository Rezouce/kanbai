# TASK 197 — Ne pas laisser de fichiers ni de projets orphelins

**Origine** : Kanbai.md TASK 027 et 029 (images et pièces jointes de la description et du DoD), TASK 020 et 026 (projet créé via l'autocomplétion). Audit de conformité du 2026-11-17.

**Priorité** : mineure.

**Dépend de** : aucune. TASK 196 (point 3) touche aussi `TaskEditing` et `TaskAttachments` : ne pas confier en parallèle.

## Constat

1. **Images de description ou de DoD conservées après « Annuler »**
   - Où : `frontend/src/components/richtext/RichTextEditor.vue` (vers les lignes 132 à 154) téléverse le fichier dès l'insertion (contexte `description` ou `dod`) ; `frontend/src/components/task/TaskContentEditor.vue` : « Annuler » n'émet que `cancel` ; `src/Service/Task/TaskEditing.php` ne nettoie rien.
   - Scénario : l'utilisateur insère une image dans l'éditeur de modification, puis annule (ou retire l'image avant d'enregistrer). La ligne et le fichier restent ; ils apparaissent dans « Pièces jointes » de la tâche et ne disparaissent que par suppression manuelle ou suppression physique de la tâche.
2. **Projet créé par le brouillon de tâche puis abandonné**
   - Où : `frontend/src/views/BacklogView.vue`, `createDraft()` (vers les lignes 405 à 437) envoie `projectName` ; `closeForm()` (vers les lignes 370 à 387) ne supprime que la tâche brouillon.
   - Scénario : dans « Nouvelle tâche », l'utilisateur saisit un nouveau nom de projet, ajoute une image (ce qui crée le brouillon via `POST /api/tasks`, et donc le projet), puis annule. La tâche brouillon est supprimée physiquement, mais le projet reste et sera proposé à l'autocomplétion.

## Travail attendu

1. Point 1 : à l'enregistrement de la description ou du DoD, supprimer (base et stockage, après le flush) les pièces jointes de contexte `description` / `dod` de la tâche qui ne sont plus référencées ni par la description ni par le DoD. À l'annulation, le frontend supprime les fichiers téléversés pendant la session d'édition et non référencés par le contenu enregistré.
   - Attention : la suppression d'une pièce jointe réinitialise les approvals d'une tâche Ready (TASK 031). Le nettoyage d'un fichier jamais enregistré dans le contenu n'est pas une modification du contenu : décider s'il réinitialise ou non, et consigner la décision dans `Kanbai.md` §15 (par défaut : ne réinitialise pas).
2. Point 2 : quand le brouillon a créé le projet, l'annulation supprime aussi ce projet s'il n'est référencé par aucune autre tâche (ni figé par un sprint clos, TASK 156). Piste : le `POST /api/tasks` indique si le projet a été créé (`projectCreated`), ou le frontend crée le projet seulement à l'enregistrement final.

## DoD

- [ ] Test fonctionnel : une pièce jointe de description téléversée puis absente du contenu enregistré est supprimée (ligne et fichier).
- [ ] Test Vitest : « Annuler » dans l'éditeur supprime le fichier téléversé pendant l'édition.
- [ ] Test Vitest (`BacklogView` avec le faux backend) : annuler une nouvelle tâche dont le brouillon a créé un projet ne laisse pas ce projet.
- [ ] Décision consignée dans `Kanbai.md` §15 ; `docs/api.md` à jour si un contrat change.
