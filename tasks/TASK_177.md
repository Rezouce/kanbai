# TASK 177 — Renseigner `statusAtStart` des anciennes occurrences

**Origine** :
- Kanbai.md TASK 011 : « Le modèle permet de conserver les statuts et story points de chaque participation ».
- Kanbai.md TASK 056.
- Point ouvert de la TASK 122 dans `PROGRESS.md`.

Audit du 2026-11-13.

**Priorité** : mineure. Le problème ne concerne que des données créées avant la TASK 122.

**Dépend de** : décision du responsable.

## Constat

- Depuis la TASK 122, une tâche ajoutée en cours de sprint reçoit un statut d'entrée (`src/Entity/SprintOccurrence.php:112-115`).
- La colonne `status_at_start` reste nullable (`SprintOccurrence.php:48-49`).
- Aucune migration ne renseigne les occurrences existantes ajoutées en cours de sprint : seule `Version20261102123437` touche cette colonne, et uniquement à sa création.
- Ces anciennes occurrences affichent donc un statut de début vide dans l'historique, les sprints clôturés et le rapport de réunion.

## Décision à prendre

Valeur par défaut : migration de données qui renseigne `status_at_start` de ces occurrences, avec cette règle :
- `to_do` si c'est la première participation de la tâche ;
- sinon, le `status_at_end` de la participation précédente.

Alternative : laisser la valeur vide et afficher « inconnu ».

Consigner le choix dans `Kanbai.md` §15.

## Travail attendu

1. Si la migration est retenue :
   - migration Doctrine (`make:migration` vide, puis `addSql`) ;
   - prévoir un `down()` sans perte, qui remet à NULL uniquement les lignes modifiées, repérables par `added_after_start` et une date antérieure à la TASK 122 ;
   - si possible, rendre ensuite la colonne NOT NULL.
2. Sinon, traiter la valeur vide dans l'affichage (« inconnu ») et le documenter.

## DoD

- [ ] Test d'intégration sur des données insérées comme avant la TASK 122 : après migration, `statusAtStart` est renseigné selon la règle retenue.
- [ ] La migration passe sur base vide et sur base peuplée (`migrate`, puis `down`).
- [ ] La décision est consignée dans §15.
