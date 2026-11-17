# TASK 187 — Accessibilité clavier de la sélection de sprint et du menu Kanban

**Origine** : Kanbai.md TASK 045 (sélection du sprint), TASK 057 et §14 (menus contextuels). Audit complémentaire TASK 182 du 2026-11-17.

**Priorité** : mineure.

**Dépend de** : aucune.

## Constat

1. **Borne de sélection inaccessible au clavier**
   - Où : `frontend/src/components/sprint/SprintTaskSelection.vue`, vers la ligne 48.
   - La borne se choisit uniquement par `@click` sur un `<li>`, sans `tabindex`, sans rôle et sans gestion du clavier. On ne peut donc pas sélectionner un sprint au clavier.
2. **Boutons sans libellé**
   - Où : `SprintTaskSelection.vue`, vers les lignes 58 et 66.
   - Les boutons « ↑ » et « ↓ » n'ont pas de libellé accessible.
3. **Menu du Kanban ouvert par clic droit**
   - Où : `frontend/src/views/KanbanView.vue`, vers les lignes 204 et 226.
   - Le menu ne reçoit pas le focus.
   - Échap n'est écouté que sur l'élément du menu : il ne ferme donc pas un menu ouvert à la souris. Le backlog, lui, écoute `keydown` sur le document.

## Travail attendu

- Point 1 : ajouter un `<button>` « Sélectionner jusqu'ici » par tâche, ou un rôle et un `tabindex` avec gestion d'Entrée et d'Espace.
- Point 2 : ajouter `aria-label` « Monter « titre » » et « Descendre « titre » ».
- Point 3 :
  - écouter Échap au niveau du document, comme dans le backlog ;
  - donner le focus au premier élément du menu à l'ouverture.

## DoD

- [ ] Tests Vitest :
  - sélection de la borne au clavier ;
  - libellés accessibles des flèches ;
  - Échap ferme le menu Kanban ouvert par clic droit, et le focus est sur le premier élément.
