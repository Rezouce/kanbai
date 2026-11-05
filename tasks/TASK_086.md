# TASK 086 — Éditeur riche de description et de DoD (images et pièces jointes)

**Origine** : Kanbai.md, TASK 027 (éditeur riche de description et de DoD), section 14 règle 22, section 15 (format de stockage du contenu riche).

## Constat

- Le backend valide le contenu riche (`RichTextValidator`, format TipTap JSON, images référencées comme pièces jointes de la même tâche).
- `frontend/src/components/richtext/RichTextEditor.vue:103-110` ne propose que gras, lien, H2 et H3. Il n'a ni upload d'image ni insertion de pièce jointe.
- Le composant n'est monté nulle part.
- Le DoD est affiché en texte brut (`TaskDetail.vue:47-48`, via `plainText`), donc la mise en forme et les images ne sont pas restituées.

## Travail attendu

1. Étendre `RichTextEditor` : listes, citations, code, et insertion d'image et de fichier (upload vers l'endpoint de pièces jointes avec le contexte `description` ou `dod`).
2. Utiliser le même éditeur pour la description et le DoD, à la création (TASK 085) et à l'édition.
3. Rendu en lecture seule du contenu riche (description, DoD, commentaires) avec les mêmes capacités que l'éditeur.
4. Le DoD est visible uniquement dans le détail de la tâche, jamais sur la carte Kanban ni dans la réunion manager (TASK 058).
5. Vérifier qu'un contenu sauvegardé puis rechargé est identique (aller-retour JSON).

## Définition de « terminé » (DoD)

- [ ] La description accepte la mise en forme et les images.
- [ ] Le DoD accepte la mise en forme et les images.
- [ ] Les pièces jointes peuvent être ajoutées depuis l'éditeur (avec confirmation d'anonymisation, voir TASK 087).
- [ ] Le DoD est visible dans le détail de la tâche, pas sur la carte Kanban.
- [ ] Après sauvegarde et rechargement, le contenu est identique (test de round-trip).
- [ ] Tests Vitest sur l'éditeur et tests fonctionnels sur l'enregistrement de contenu avec image.
