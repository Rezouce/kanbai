# TASK 088 — Commentaires : formulaire, édition et suppression par l'auteur

**Origine** : Kanbai.md, TASK 030 (commentaires), TASK 008 (modèle commentaires).

**Dépend de** : TASK 086 (rendu et éditeur riche), TASK 106 (détail de tâche).

## Constat

- L'API est conforme : création, édition et suppression réservées à l'auteur (`src/Controller/Api/CommentController.php:64`, `:91`, `:118`).
- Dans l'interface, `frontend/src/components/task/TaskDetail.vue:93-106` est une liste en lecture seule. Il n'y a ni formulaire, ni action d'édition, ni suppression.
- Aucun client commentaires dans `frontend/src/api`.

## Travail attendu

1. Formulaire de commentaire (contenu riche, pièces jointes via `POST /api/tasks/{id}/comments` puis `/api/comments/{id}/attachments`), disponible à tout moment, y compris sur une tâche bloquée ou dans un sprint actif.
2. Pour l'auteur uniquement : bouton édition (contenu riche) et bouton suppression avec confirmation qui précise la suppression définitive des images et pièces jointes.
3. Les commentaires d'autrui sont affichés sans actions.
4. Un commentaire n'a aucun effet sur les approvals (vérifier qu'aucun rafraîchissement ne modifie le compteur).

## Définition de « terminé » (DoD)

- [ ] Tout développeur peut commenter une tâche depuis l'interface, y compris bloquée ou en sprint actif.
- [ ] Les commentaires acceptent le contenu riche, les images et les fichiers.
- [ ] Seul l'auteur voit et utilise les actions d'édition et de suppression.
- [ ] La suppression demande confirmation et supprime définitivement images et pièces jointes.
- [ ] Les commentaires sont affichés avec auteur et date.
- [ ] Tests Vitest sur le formulaire et tests fonctionnels sur les droits d'édition.
