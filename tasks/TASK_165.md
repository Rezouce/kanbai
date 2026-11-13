# TASK 165 — Commentaires : fichier seul, boutons image et fichier, confirmation par fichier

**Origine** : Kanbai.md TASK 030 (« Un commentaire possède les mêmes capacités de contenu riche que la description » ; « Les commentaires acceptent du texte riche, des images et des fichiers ») et TASK 029 (« La confirmation d'anonymisation est obligatoire dans l'interface pour chaque ajout »). Audit du 2026-11-13.

**Priorité** : mineure.

**Dépend de** : aucune.

## Constat

Tous les points concernent `frontend/src/components/task/TaskComments.vue`.

1. **Commentaire avec un fichier seul impossible.**
   - La ligne 66 envoie d'abord `addComment(taskId, content)`, avec un contenu `null` si rien n'a été saisi.
   - Le backend répond alors 422 :
     - `content` null : `src/Controller/Api/CommentController.php:75-77` ;
     - document vide : `Comments::checkContent`, `EmptyCommentException`.
   - Les fichiers ne partant qu'après la création du commentaire, l'utilisateur obtient une erreur et aucun fichier n'est ajouté.
2. **Éditeur de commentaire sans boutons Image ni Fichier.**
   - Les éditeurs de création (ligne 176) et d'édition (ligne 145) ne passent ni `taskId` ni `resolveTaskId` à `RichTextEditor`, qui n'affiche donc pas ces boutons (`RichTextEditor.vue:199`).
   - En création, les fichiers ne peuvent être ajoutés qu'à la fin du contenu, via un champ séparé.
   - En édition, l'auteur ne peut ajouter aucune image ni aucun fichier.
3. **Une seule confirmation pour plusieurs fichiers.**
   - Une seule confirmation d'anonymisation (`window.confirm`, ligne 60) couvre tous les fichiers choisis.
   - Chaque envoi passe ensuite `confirm: () => true` (ligne 75).
   - Ailleurs, la confirmation est faite fichier par fichier : éditeur riche, pièces jointes directes et formulaire de création.

## Travail attendu

1. Permettre un commentaire composé uniquement de fichiers. Deux options :
   - côté serveur, accepter un contenu vide si des fichiers accompagnent la création, via le chemin `addWithFiles` déjà utilisé par le MCP ;
   - côté client, générer un contenu minimal qui référence les fichiers.
   Choisir la solution la plus simple qui ne contourne pas `EmptyCommentException` pour un commentaire réellement vide.
2. Donner aux éditeurs de commentaire les mêmes boutons Image et Fichier que la description, avec la confirmation d'anonymisation à chaque ajout et le contexte de pièce jointe « commentaire » :
   - en création, cela suppose de créer le commentaire avant, ou d'utiliser un brouillon ;
   - en édition, l'id du commentaire est connu.
3. Demander la confirmation d'anonymisation pour chaque fichier, avec le même composant que les autres points d'ajout.

## DoD

- [ ] Test Vitest : envoyer un commentaire avec un fichier et sans texte réussit, et le fichier est rattaché.
- [ ] Test Vitest : l'édition d'un commentaire permet d'insérer une image, avec confirmation.
- [ ] Test Vitest : choisir 2 fichiers déclenche 2 confirmations, et refuser la seconde n'envoie que le premier fichier.
- [ ] Les commentaires n'affectent toujours pas les approvals (test existant).
