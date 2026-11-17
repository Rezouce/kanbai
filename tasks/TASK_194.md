# TASK 194 — Déblocage : place du remplaçant et conséquences affichées

**Origine** : Kanbai.md TASK 042 (« L'utilisateur peut remplacer le premier assigné pour débloquer », « Le remplacement ne supprime pas les autres assignés »), TASK 071 (« Les confirmations affichent clairement les conséquences »). Audit de conformité du 2026-11-17.

**Priorité** : mineure.

**Dépend de** : décision produit pour le point 1 (règle par défaut proposée ci-dessous).

## Constat

1. **Le remplaçant est ajouté en dernière position, pas à la place du premier assigné**
   - Où : `src/Service/Task/TaskUnblocking.php` (vers les lignes 80 à 83) retire `$assignees[0]` puis appelle `TaskAssignments::assignSelfToUnblock()`, qui passe par `Task::assign()` : ajout en fin de liste (`src/Entity/Task.php`, vers les lignes 390 à 404, ordre par `assignedAt`).
   - Scénario : assignés [A, B, C]. D, non assigné, choisit « Remplacer le premier assigné ». Résultat : [B, C, D]. B devient le premier assigné ; un déblocage suivant par un autre non-assigné remplacerait B.
   - `docs/api.md` (vers la ligne 742) annonce « `replace_first` replaces the first assignee with him ». L'ordre est figé à la clôture (TASK 156) et affiché dans le rapport de réunion.
2. **La boîte de déblocage annonce des conséquences fausses ou incomplètes**
   - Où : `frontend/src/components/task/UnblockTaskAction.vue` : `consequences` (vers la ligne 30) appelle toujours `consequencesOf('unblock', { taskTitle })` sans `choice` ; la note de remplacement (vers la ligne 78) n'apparaît que s'il y a plus d'un assigné. Le texte prévu pour `replace_first` dans `frontend/src/components/confirm/sensitiveOperations.ts` (vers les lignes 105 à 110) n'est jamais utilisé.
   - Un développeur déjà assigné voit « Vous serez assigné à la tâche », ce qui est faux.
   - Avec un seul assigné X, le choix « Remplacer le premier assigné » ne dit pas que X sera retiré.

## Décision à prendre (point 1)

- **(a)** Le remplaçant prend la position du premier assigné (règle par défaut proposée : c'est le sens de « remplacer » et ce qu'annonce la doc).
- **(b)** Ajout en fin de liste, comme aujourd'hui ; la doc est corrigée.

Consigner la décision dans `Kanbai.md` §15.

## Travail attendu

1. Si (a) : donner au remplaçant la position du premier assigné (par exemple en reprenant son `assignedAt`, ou via une position explicite), dans `TaskAssignments` / `Task`, sans toucher aux autres assignés. Attention à la contrainte d'unicité notée en TASK 006 (retrait puis ajout dans le même flush).
2. Point 2 : conséquences calculées selon le cas :
   - acteur déjà assigné : déblocage simple, sans « vous serez assigné » ;
   - choix `self` : « Vous serez ajouté aux assignés » ;
   - choix `replace_first` : « X sera retiré des assignés et remplacé par vous », quel que soit le nombre d'assignés (texte de `sensitiveOperations.ts`).

## DoD

- [ ] Test fonctionnel (si (a)) : assignés [A, B, C], déblocage `replace_first` par D → [D, B, C] dans le détail et dans l'occurrence figée à la clôture.
- [ ] Tests Vitest de `UnblockTaskAction` : texte exact pour un assigné, pour `self`, et pour `replace_first` avec un seul assigné.
- [ ] `docs/api.md` et `Kanbai.md` §15 à jour.
