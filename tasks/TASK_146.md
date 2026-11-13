# TASK 146 — Clôture en deux clics : ne jamais envoyer de valeurs périmées

**Origine** : Kanbai.md, TASK 052 et 054 :
- « Après validation de la page de clôture, un second clic sur Terminer sprint clôture définitivement le sprint » ;
- « Les données historiques sont immuables ».

Audit du 2026-11-13.

**Priorité** : majeure. La donnée historique enregistrée est fausse et ne peut plus être corrigée.

**Dépend de** : aucune. À coordonner avec TASK 145 (mêmes fichiers).

## Constat

Dans `frontend/src/views/BacklogView.vue` :
- `checkClosing` (`:687-704`) mémorise dans `closingEntries` les entrées validées ;
- `finalizeClosing` (`:719-725`) envoie ces entrées mémorisées à `POST /api/teams/{id}/active-sprint/closing` ;
- le bouton « Terminer sprint » (`:778-786`) reste affiché tant que `closingEntries !== null`.

Or `frontend/src/components/sprint/SprintClosingPreparation.vue:24-34` n'émet que `back` et `submit`. Aucun événement ne signale qu'un champ a changé.

Scénario qui échoue :
1. L'utilisateur clique sur « Vérifier ».
2. Il corrige un nombre de réalisés ou un commentaire.
3. Il clique sur « Terminer sprint » et confirme.
4. Ce sont les anciennes valeurs qui sont enregistrées dans l'historique immuable, sans aucun avertissement.

## Travail attendu

1. Invalider la validation dès qu'une saisie change :
   - `SprintClosingPreparation` émet un événement (`change`) à chaque modification ;
   - `BacklogView` remet alors `closingEntries` à `null` : le bouton final disparaît et il faut revérifier.
2. Alternative acceptable : le bouton final relit les valeurs courantes du composant et les revalide avant l'envoi.

Dans tous les cas, ce qui part au serveur doit être ce qui est affiché.

## DoD

- [ ] Test Vitest : après « Vérifier », la modification d'une valeur fait disparaître « Terminer sprint », ou bien la clôture envoie la nouvelle valeur.
- [ ] Test Vitest : le corps de la requête de clôture correspond aux valeurs affichées.
- [ ] Le parcours nominal (vérifier, puis terminer sans rien modifier) fonctionne toujours.
