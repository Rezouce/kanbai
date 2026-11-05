# TASK 079 — Monter la navigation principale et le routage de l'interface

**Origine** : Kanbai.md, TASK 069 (navigation principale), et prérequis de toutes les tâches d'interface (070 à 107).

## Constat

- `frontend/src/App.vue:13-21` déclare les sections (backlog, Kanban, sprints clôturés, équipes, projets, types, paramètres) mais ne fait qu'un `switch` d'état.
- `frontend/src/App.vue:111-121` n'affiche que le titre de la section et l'état API/base. Aucun contenu de section n'est rendu.
- Il n'existe pas de routeur (pas de `vue-router`). Les composants `components/sprint/*`, `components/task/*`, `components/richtext/*`, `components/confirm/*` ne sont importés par aucune vue.
- Conséquence : l'application n'est pas utilisable pour gérer des tâches ou des sprints, alors que le backend et ses API sont en place.
- Les liens reçus par e-mail (invitation, réinitialisation) pointent aussi vers des routes SPA inexistantes (voir TASK 080).

## Travail attendu

1. Introduire un routage SPA (ex. `vue-router`, version figée et récente) avec une route par section : `/backlog`, `/kanban`, `/sprints/closed`, `/teams`, `/projects`, `/types`, `/account`. Les routes publiques (connexion, invitation, réinitialisation) sont traitées par TASK 080.
2. Le contenu de chaque route est une vue dédiée. Les vues elles-mêmes sont implémentées par les tâches suivantes ; cette tâche se limite au routage, à la navigation et au shell.
3. Garder le sélecteur d'équipe visible dans le shell. L'équipe sélectionnée est persistée côté serveur (`PUT /api/me/selected-team`) et restaurée à la connexion, comme l'indique le DoD.
4. Le serveur Symfony doit renvoyer le shell SPA pour toutes les routes frontend (vérifier `SpaController`), sans capturer `/api`, `/mcp` ni `/_profiler`.
5. Navigation au clavier et `aria-current` sur l'entrée active (déjà partiellement présent).

## Définition de « terminé » (DoD)

- [ ] Toutes les sections (backlog, Kanban, sprints clôturés, équipes, projets, types, paramètres du compte) sont accessibles depuis la navigation et ont une URL propre.
- [ ] Le rechargement d'une URL de section restaure la bonne vue (après authentification).
- [ ] L'équipe sélectionnée est visible et modifiable depuis le shell, et conservée entre les connexions.
- [ ] Le layout est desktop uniquement (pas de contrainte mobile).
- [ ] Les sections respectent les règles d'accès métier (tout développeur authentifié voit tout).
- [ ] Un test Vitest couvre la navigation et le changement d'équipe ; un test fonctionnel Symfony vérifie que le shell répond sur les routes frontend sans capturer `/api`.
