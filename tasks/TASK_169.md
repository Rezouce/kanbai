# TASK 169 — Gérer les types des équipes archivées dans l'écran des types

**Origine** : Kanbai.md TASK 021 (« Un type ne peut pas être supprimé tant qu'il est associé à une équipe »), TASK 023, TASK 024 et TASK 025. Audit du 2026-11-13.

**Priorité** : mineure.

**Dépend de** : aucune.

## Constat

- `frontend/src/views/TaskTypesView.vue:78-80` ne propose que les équipes actives.
- Le backend autorise pourtant, sur une équipe archivée, la modification des règles et la dissociation (`src/Service/TaskType/TeamTaskTypeAssociation.php:103-104`, `src/Service/TaskType/TeamTaskTypeRules.php:17`).
- Conséquences :
  - un type associé à une équipe archivée ne peut pas être dissocié depuis l'interface ;
  - sa suppression simple (TASK 021, qui exige une dissociation préalable) est donc impossible à l'écran ;
  - il ne reste que la suppression globale avec remplacement.
- La boîte de dialogue de suppression (`TaskTypesView.vue:260-261, 342-345`) impose un type de remplacement dès que `impact.teams` n'est pas vide, même quand aucune tâche n'utilise le type. Le remplacement est alors associé automatiquement à ces équipes (TASK 025), ce qui crée des associations inutiles.

## Travail attendu

1. Dans l'écran des types, afficher aussi les associations des équipes archivées, signalées comme telles, avec règles et dissociation disponibles. L'association d'un nouveau type à une équipe archivée reste refusée (choix TASK 022).
2. Dans la boîte de suppression, quand aucune tâche n'utilise le type, proposer la suppression sans remplacement. Selon la note TASK 129, elle dissocie implicitement le type. Vérifier ce que le backend accepte : sans remplacement, la suppression est aujourd'hui refusée tant qu'une association existe. Si besoin, faire évoluer la règle et la consigner dans §15.

## DoD

- [ ] Test Vitest : une association à une équipe archivée est visible et peut être dissociée.
- [ ] Test Vitest et test fonctionnel : un type associé à des équipes, mais utilisé par aucune tâche, est supprimable sans choisir de remplacement (selon la décision retenue).
