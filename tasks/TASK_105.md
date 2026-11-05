# TASK 105 — MCP : pièces jointes, contenu riche et fichiers (décision de périmètre requise)

**Origine** : Kanbai.md, TASK 062 (récupération d'une tâche : « les pièces jointes et références de contenu riche sont accessibles »), TASK 064 (création MCP : « images et fichiers peuvent être ajoutés avec les mêmes capacités techniques que l'interface »), TASK 067 (commentaires MCP : « le commentaire accepte les mêmes capacités de contenu riche »), TASK 068 (interdictions MCP).

## Constat

1. **Téléchargement des pièces jointes (062)** : `get_task` renvoie l'URL des pièces jointes, mais `/api/attachments/{id}` est derrière le firewall de session. Le jeton Bearer est refusé sur `/api` (`tests/Functional/Mcp/ForbiddenOperationsTest.php:28`). `docs/mcp.md:130` indique que le téléchargement n'est pas disponible via MCP. Un agent ne peut donc pas lire une pièce jointe.
2. **Création avec fichiers (064)** : `create_task` n'a pas de paramètre `files`. `src/Service/Task/TaskCreation.php:125-127` refuse les nœuds image et pièce jointe dans la description ou le DoD. Aucun outil MCP ne peut ajouter de pièce jointe à la description ou au DoD, et TASK 068 interdit de modifier le DoD après création. La contrainte de 064 et les interdictions de 068 sont contradictoires en l'état.
3. **Commentaire riche (067)** : `add_comment` accepte `files` en base64, mais `McpCommentAddition` ne permet pas au `content` de référencer ces fichiers. Les nœuds image sont refusés (`docs/mcp.md:204-205`). Le contenu riche avec image n'est donc pas possible.

## Travail attendu

1. **Décision préalable** (à consigner dans `PROGRESS.md` ou `docs/mcp.md`) : pour 064, le DoD est-il créé avec des images ? Recommandation : accepter `files` dans `create_task` pour la description uniquement, et le DoD reste textuel si TASK 068 l'exige.
2. Ajouter un outil MCP de lecture d'une pièce jointe (contenu base64 ou ressource MCP), limité aux pièces jointes d'une tâche accessible par ID, avec les mêmes règles d'accès que `get_task`.
3. `add_comment` : permettre au `content` de référencer les fichiers de `files` par index, résolus dans la même transaction (`Comments::addWithFiles`), pour atteindre les mêmes capacités que l'interface.
4. Mettre à jour `docs/mcp.md` (liste des outils, erreurs, exemples) et le test `ForbiddenOperationsTest` si le périmètre change.

## Définition de « terminé » (DoD)

- [ ] La décision sur le périmètre des fichiers MCP est prise et documentée.
- [ ] Un agent peut lire une pièce jointe d'une tâche accessible, avec le jeton MCP seul.
- [ ] `create_task` accepte les fichiers selon la décision, et le DoD reste non vide.
- [ ] Un commentaire MCP peut contenir une image ou un fichier référencé dans son contenu riche.
- [ ] Les interdictions de TASK 068 restent respectées (aucune modification du DoD, du titre, des story points, des assignés).
- [ ] Tests fonctionnels MCP pour chaque nouvel outil et cas de refus.
