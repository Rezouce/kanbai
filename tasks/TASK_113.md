# TASK 113 — Permettre images et pièces jointes dans le formulaire de création de tâche

**Origine** : Kanbai.md, TASK 026 (création), 027 (éditeur riche : les deux champs peuvent contenir des images et pièces jointes). Audit du 2026-11-09.

**Priorité** : moyenne.

**Dépend de** : TASK 110 (même éditeur).

## Constat

- Dans le formulaire backlog (`frontend/src/views/BacklogView.vue:732-740`), `RichTextEditor` est monté sans `taskId`.
- `RichTextEditor.vue:119-120` et `:168` n'affichent le bouton image et fichier que si un `taskId` existe : à la création, impossible d'ajouter une image ou un fichier.
- La règle backend (`RichTextValidator`, images = pièces jointes de la même tâche) impose de créer la tâche avant d'uploader.

## Travail attendu

Choisir et appliquer une stratégie, documentée dans `docs/api.md` :

- **Option retenue par défaut** : à la création, le formulaire crée d'abord la tâche (sans description si besoin, en brouillon), puis l'éditeur reçoit le `taskId` et l'upload devient possible. Si la création est annulée, rien n'est persisté.
- Alternative acceptable : bloquer le bouton et expliquer à l'utilisateur qu'il doit créer la tâche puis éditer ; dans ce cas la DoD de TASK 027 n'est pas atteinte et il faut le signaler dans `PROGRESS.md`.

Dans tous les cas, appliquer la confirmation d'anonymisation (TASK 029) à chaque upload.

## Définition de « terminé » (DoD)

- [ ] Depuis le formulaire de création, l'utilisateur peut insérer une image ou un fichier dans la description ou le DoD.
- [ ] L'upload exige la confirmation d'anonymisation (une par ajout).
- [ ] Une création annulée ne laisse aucune tâche ni pièce jointe orpheline (test d'intégration).
- [ ] Le contenu riche est relu correctement après création (test Vitest + test Symfony).
- [ ] La stratégie retenue est décrite dans `docs/api.md`.
