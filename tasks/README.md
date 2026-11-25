# Tâches issues de l'audit de conformité du 2026-11-13

Audit de `Kanbai.md` (TASK 001 à 077, règles transverses §14, décisions §15) confronté au code de `main` au commit `002a3f2`.

État au moment de l'audit :
- PHPUnit : 3080 tests OK, 1 sauté (`BackupSecretsTest`, faute de `sh` POSIX sous Windows) ;
- Vitest : 1093 tests OK ;
- `vue-tsc --noEmit` : OK ;
- `doctrine:schema:validate` : OK sur une base migrée.

**Aucun des problèmes ci-dessous n'est détecté par les tests existants.**

Les numéros de ligne cités ont été relevés pendant l'audit. Relisez le code avant de modifier : il a pu bouger.

## À lire avant toute tâche

- `AGENTS.md` : conventions Symfony (attributs, autowiring, `#[MapRequestPayload]`, migrations Doctrine uniquement, `symfony/lock`, tests `WebTestCase`/`KernelTestCase`).
- `Kanbai.md` :
  - la DoD de la ou des TASK d'origine citées dans la tâche ;
  - les règles transverses (§14) ;
  - les décisions déjà actées (§15).

  Une nouvelle décision produit se consigne dans §15, au même format que les entrées existantes (« règle par défaut, décision produit à valider »).
- `docs/architecture.md` : découpage `src/Domain` (règles pures), `src/Service` (services applicatifs), `src/Controller/Api`, `src/Mcp`.
- `docs/api.md`, `docs/mcp.md`.
- `PROGRESS.md` est tenu par l'orchestrateur : ne le modifiez pas, sauf demande explicite (voir TASK 180).

## Environnement

- **PHP** : PHP 8.4 n'est disponible que via PowerShell (`php` = `C:\Users\sebastien.breysse\bin\php.bat`), pas via Git Bash.
- **Base de données** : PostgreSQL dans le conteneur docker `kanbai-database-1`, port hôte 5433.
- **Fichiers locaux non versionnés** : `.env.local` et `.env.test.local` (`APP_SECRET`, `MCP_TOKEN_ENCRYPTION_KEY`, `DATABASE_URL`, `POSTGRES_PASSWORD`). Dans un nouveau worktree :
  1. copiez-les depuis un worktree existant (ex. `.claude/worktrees/execute-tasks-with-agents-ff3758/`) ;
  2. lancez `composer install` ;
  3. lancez `npm ci` dans `frontend/`.
- **Tests PHP isolés par agent** :
  - lancement : `pwsh bin/test.ps1 -Token _<id> [chemin]` (crée et migre `app_test_<id>`) ;
  - nettoyage : `pwsh bin/test.ps1 -Token _<id> -Drop` ;
  - la suite complète dure environ 7 minutes.
- **Tests frontend** : `cd frontend; npm test` puis `npm run type-check`.
- **Migrations** : une seule migration générée à la fois. `make:migration` compare avec la base dev partagée `app`, qui avait 5 migrations de retard au moment de l'audit : migrez-la d'abord.

## Définition de « terminé » commune

En plus de la DoD propre à chaque tâche :
- un test exerce le comportement comme un appelant (requête HTTP, appel d'outil MCP ou montage du composant Vue). Il échouait avant la correction et passe après ;
- la suite PHP complète et la suite frontend (`npm test`, `npm run type-check`) sont vertes ;
- `docs/api.md` et `docs/mcp.md` sont à jour si un contrat change (`ApiDocumentationTest` et `McpToolsDocumentationTest` restent verts) ;
- toute décision produit prise par défaut est consignée dans `Kanbai.md` §15.

## Index

| Task | Titre | Gravité |
|---|---|---|
| 144 | Permettre la création du premier compte | bloquant |
| 145 | Aligner le champ commentaire de clôture sur la règle serveur | bloquant |
| 146 | Clôture en deux clics : ne jamais envoyer de valeurs périmées | majeur |
| 147 | Refuser le déblocage d'une tâche archivée | majeur |
| 148 | Changer le projet et le type d'une tâche depuis l'interface | majeur |
| 149 | Ajouter la déconnexion et gérer la perte de session | majeur |
| 150 | Rendre consultables les équipes archivées dans l'interface | majeur |
| 151 | Afficher les avatars dans les historiques | majeur |
| 152 | Aligner les actions proposées sur les règles serveur | majeur |
| 153 | Utiliser le contrôle de version et convertir ses conflits en 409 | majeur |
| 154 | Verrouiller les écritures de pièces jointes et de commentaires | majeur |
| 155 | Confirmer la suppression et l'archivage d'une équipe | majeur |
| 156 | Rapport de réunion : sprint actif et données figées | majeur |
| 157 | Donner un sens au filtre « équipe » | majeur |
| 158 | Adapter les options de filtres à chaque vue | mineur |
| 159 | Décider du report des story points restants après clôture | majeur |
| 160 | Réparer le serveur de développement Vite | majeur |
| 161 | Corriger la documentation MCP | majeur |
| 162 | Consigner les écarts entre la spec et les décisions TASK 121 et 127 | mineur |
| 163 | Démarrage de sprint : exclure au lieu de bloquer | mineur |
| 164 | Sélection de sprint : conserver la borne et la revérifier au démarrage | mineur |
| 165 | Commentaires : fichier seul, boutons image et fichier, confirmation par fichier | mineur |
| 166 | Champ story points de l'édition : décimales et message d'erreur | mineur |
| 167 | Autocomplétion : signaler un projet archivé | mineur |
| 168 | Afficher et filtrer le type d'origine dans les historiques de sprint | mineur |
| 169 | Gérer les types des équipes archivées dans l'écran des types | mineur |
| 170 | Affichage du blocage et actions depuis le Kanban | mineur |
| 171 | Traduire et formater les écrans de sprint et d'historique | mineur |
| 172 | Robustesse des outils MCP | mineur |
| 173 | Durcissements de sécurité | mineur |
| 174 | Corrections techniques diverses | mineur |
| 175 | Supprimer les doublons de règles métier côté frontend | mineur |
| 176 | Textes et configuration des écrans d'authentification | mineur |
| 177 | Renseigner `statusAtStart` des anciennes occurrences | mineur |
| 178 | Clôture : comparaison flottante et tâches sans story points initiaux | mineur |
| 179 | MCP : points à arbitrer sur `get_task` et `start_task` | mineur |
| 180 | Mettre à jour PROGRESS.md | mineur |
| 181 | Exécuter le test de secrets des sauvegardes et relire la restauration | mineur |
| 182 | Compléter l'audit sur les zones non couvertes | mineur |
| 183 | API : corriger les erreurs mal converties | majeur |
| 184 | Permettre de clôturer le sprint actif d'une équipe archivée | majeur |
| 185 | Démarrage et ajout au sprint : suivre le verdict du serveur et empêcher le double envoi | mineur |
| 186 | Backlog et Kanban : ne pas laisser de listes ni de messages périmés | mineur |
| 187 | Accessibilité clavier de la sélection de sprint et du menu Kanban | mineur |
| 188 | Traduire les libellés et messages encore en anglais | mineur |
| 189 | Défauts relevés en déroulant les parcours dans un navigateur | mineur |
| 190 | Ajouter un petit jeu de tests de bout en bout (Playwright) | mineur |
| 191 | Sessions et mots de passe : fermer les derniers accès indus | majeur |
| 192 | Avertissement de capacité : seuil exact et confirmation explicite | mineur |
| 193 | Sprint clôturé : afficher les valeurs figées à la clôture | mineur |
| 194 | Déblocage : place du remplaçant et conséquences affichées | mineur |
| 195 | Compteur d'approvals aligné sur Ready for work | mineur |
| 196 | Concurrence : verrous manquants (blocage, création, édition) | mineur |
| 197 | Ne pas laisser de fichiers ni de projets orphelins | mineur |
| 198 | Confirmation d'anonymisation : en français, par fichier nommé | mineur |
| 199 | Interface : refus traduits et actions incohérentes avec le serveur | mineur |
| 200 | MCP : équipes archivées, désactivation, journaux et documentation | mineur |
| 201 | CLI npm : socle du paquet et contrat commun | évolution |
| 202 | CLI npm : conversion Markdown ↔ TipTap | évolution |
| 203 | CLI npm : commandes de lecture | évolution |
| 204 | CLI npm : commandes d'écriture | évolution |
| 205 | CLI npm : documentation et instructions pour agents | évolution |
| 206 | CLI npm : test d'intégration contre le vrai serveur | évolution |

Les TASK 201 à 206 ajoutent un CLI npm (`cli/`), client du serveur MCP existant. Ordre : 201 seule (elle fixe le contrat et crée un fichier par commande) ; puis 202, 203, 204 et 205 en parallèle (fichiers disjoints, aucune dépendance ajoutée) ; puis 206.

Les TASK 183 à 190 sont issues de l'audit complémentaire de la TASK 182 (2026-11-17), fait sur `main` après fusion des TASK 144 à 181. 185 et 186 touchent toutes deux `BacklogView.vue` (à ne pas confier en parallèle) ; 188 touche aussi `BacklogView.vue` et `KanbanView.vue`.

Les TASK 191 à 200 sont issues de l'audit de conformité du 2026-11-17, fait après la TASK 189 (PHPUnit 3251 tests OK, Vitest 1397 tests OK, type-check OK). Le défaut le plus grave de cet audit (XSS stockée via un avatar SVG) a été corrigé directement (commit e79da68) et n'a pas de fichier de tâche. Les TASK 194 et 200 attendent une décision produit (règle par défaut proposée dans chaque fichier). Ne pas confier en parallèle : 194 et 199 (`UnblockTaskAction.vue`) ; 196 et 197 (`TaskEditing`, `TaskAttachments`) ; 192 et 197 (`BacklogView.vue`).

Ordre conseillé :
1. 144 et 145 (bloquants) ;
2. 147, 152 et 153 (elles touchent `TaskActions` et l'édition, à faire dans cet ordre ou par un seul agent) ;
3. le reste.

Tâches qui touchent les mêmes fichiers, à ne pas confier en parallèle :
- 145, 146, 175 et 178 (`SprintClosingPreparation.vue`, `closingEntry.ts`, `BacklogView.vue`) ;
- 147 et 152 (`TaskActions.php`) ;
- 148 et 153 (`TaskContentEditor.vue`, `api/tasks.ts`) ;
- 157 et 158 (filtres) ;
- 156 et 168 (`MeetingReport`, `ClosedSprintConsultation`).
