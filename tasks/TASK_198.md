# TASK 198 — Confirmation d'anonymisation : en français, par fichier nommé

**Origine** : Kanbai.md TASK 029 (« La confirmation d'anonymisation est obligatoire dans l'interface pour chaque ajout »), TASK 071 (« Les confirmations affichent clairement les conséquences »). Décisions §15 TASK 165 (une confirmation par fichier) et TASK 188 (interface en français). Audit de conformité du 2026-11-17.

**Priorité** : mineure.

**Dépend de** : aucune.

## Constat

- Où :
  - `frontend/src/api/attachments.ts` (vers les lignes 35 à 37) : `ANONYMIZATION_MESSAGE` est en anglais (« Confirm that the content of this file is anonymized… ») ;
  - `frontend/src/components/richtext/RichTextEditor.vue` (vers les lignes 57, 135 et 144) et `frontend/src/components/task/TaskComments.vue` (vers la ligne 104) utilisent `window.confirm` avec ce message, sans le nom du fichier ;
  - `consequencesOf('anonymization')` de `frontend/src/components/confirm/sensitiveOperations.ts` existe mais n'est pas utilisé ici.
- Dans les commentaires, `files.value.filter(() => window.confirm(ANONYMIZATION_MESSAGE))` affiche N boîtes identiques.
- Scénario : l'utilisateur joint 3 fichiers à un commentaire. Il voit 3 boîtes anglaises identiques, ne peut pas savoir quel fichier il refuse, et les fichiers refusés sont écartés sans message.
- Vérifier aussi les autres points d'ajout (pièces jointes directes de la tâche, création de tâche).

## Travail attendu

1. Un message en français qui nomme le fichier (« Le contenu de « rapport.pdf » est-il anonymisé ? Kanbai n'anonymise rien automatiquement. »), défini une seule fois (`consequencesOf('anonymization', { fileName })` ou équivalent).
2. Utiliser ce message à chaque ajout de fichier (éditeur riche, commentaires, pièces jointes directes, création), avec une boîte par fichier.
3. Après refus, signaler les fichiers écartés (« « rapport.pdf » n'a pas été ajouté : anonymisation non confirmée »).
4. Optionnel : remplacer `window.confirm` par la boîte `ConfirmedAction` déjà utilisée ailleurs, si c'est simple.

## DoD

- [ ] Tests Vitest : la confirmation est en français et cite le nom du fichier ; avec 2 fichiers dont 1 refusé, seul l'autre est envoyé et le refusé est signalé.
- [ ] Aucun texte de confirmation d'anonymisation en anglais ne subsiste (`grep -rn "anonymized" frontend/src` hors tests).
