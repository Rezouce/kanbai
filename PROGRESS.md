# Kanbai — Suivi d'avancement

Specs : `Kanbai.md` (77 tasks, phases A à H). Ce fichier est tenu par l'orchestrateur uniquement.

## Décisions techniques

| Sujet | Choix |
|---|---|
| Backend | Symfony 8.1, PHP 8.4, Doctrine ORM 3 |
| Base | PostgreSQL 16 via le `compose.yaml` du projet (port hôte 5433) ; base de test suffixée `_test` |
| Frontend | SPA Vue 3 + TypeScript + Vite dans `frontend/`, tests Vitest ; Symfony = API JSON sous `/api` |
| MCP | `symfony/mcp-bundle` (même kernel que l'API) |
| IDs / dates | Entiers auto-générés ; `DateTimeImmutable` en UTC |

## Processus

Pour chaque task : un subagent écrit les tests (commit), puis un autre subagent implémente sans toucher aux tests (commit).
Si un test est faux, l'implémenteur remonte le problème et un subagent dédié corrige le test.
Au plus 4 subagents en parallèle (3 jusqu'à la TASK 026), jamais sur les mêmes fichiers. Pause pour validation toutes les 4 tasks (2 jusqu'à la TASK 026).

## Avancement

Légende : ⬜ à faire · 🧪 tests écrits · 🔧 implémentation en cours · ✅ terminé · ⚠️ bloqué

| Task | Titre | Tests | Impl. | Statut | Notes |
|---|---|---|---|---|---|
| 001 | Socle technique et architecture | ✅ 1afc296 | ✅ 41ac33a | ✅ | `pdo_pgsql` activé dans le php.ini local (sauvegarde `php.ini.bak-kanbai`) ; `allow-contrib: true` pour dama/doctrine-test-bundle ; `symfony serve` KO localement (log verrouillé), `php -S` en secours |
| 002 | Modèle développeurs | ✅ a0af571 | ✅ 7fec8c2 | ✅ | `MCP_TOKEN_ENCRYPTION_KEY` ; type de date `UtcDateTimeImmutableMicroType` (timestamptz(6)) obligatoire pour toutes les dates ; `password` NOT NULL (à revoir en 013/014 si besoin) |
| 003 | Modèle équipes et appartenances | ✅ 771bf5d | ✅ b179de7 | ✅ | ManyToMany porté par Team (`team_member`) ; liste des équipes d'un dev via `TeamRepository::findByMember()` ; changer les membres ne touche pas `updatedAt` |
| 004 | Modèle projets | ✅ 310884f | ✅ 3f406bf | ✅ | Test « risky » (indépendance Team) remonté → corrigé (89e7890). Reportés en 006 : suppression interdite si tâches (FK RESTRICT), plusieurs équipes sur un projet. À trancher en 020 : unicité du nom |
| 005 | Modèle types de tâches | ✅ 7767ce8 + af83b54 | ✅ 547f921 + 7ce6da0 | ✅ | Association type/équipe = entité `TeamTaskType` (règles ajoutées en 007) ; soft delete ; 8 types seedés par migration. Reporté en 006 : refus de suppression si tâches. À trancher en 021 : unicité du nom |
| 006 | Modèle tâches | ✅ e4f224f | ✅ afbc39e | ✅ | Contenu riche = JSON TipTap/ProseMirror en colonne `json` (pas jsonb) ; story points `?float` ; assignés ordonnés (`TaskAssignment`) ; FK RESTRICT projet/équipe/type/créateur. Attention : unassign + re-assign dans le même flush viole l'unicité |
| 007 | Modèle règles type/équipe | ✅ db3b5df | ✅ f8e7cec | ✅ | Règles portées par `TeamTaskType` (défauts DB 2 / true). En 023 : réévaluer Ready for work au changement de règle |
| 008 | Modèles commentaires et pièces jointes | ✅ 5805a38 | ✅ ced670c | ✅ | Stockage fichiers via `KANBAI_STORAGE_DIR` (`AttachmentStorage`, clés aléatoires) ; fichiers supprimés après flush. En 034 : supprimer les fichiers lors de la suppression physique d'une tâche (la cascade DB ne le fait pas). En 027 : vérifier que les `attachmentId` appartiennent à la tâche |
| 009 | Modèle approvals | ✅ 8a8c627 | ✅ fca1ca0 | ✅ | Approbations idempotentes, créateur refusé ; `countApprovals()` compte aussi les comptes désactivés. Seuil type/équipe non appliqué (037) |
| 010 | Modèle blocages | ✅ 0f39f10 | ✅ 4dc91d7 | ✅ | Index unique partiel (1 blocage actif / tâche). Attention : débloquer puis rebloquer dans le même flush viole l'index → flusher entre les deux (041–043) |
| 011 | Modèles sprints et occurrences | ✅ 73c74c0 | ✅ dd5c4f7 | ✅ | Statut attendu calculé au démarrage (règle 058, `ExpectedStatus::forPlanned`) ; index unique partiel 1 sprint actif / équipe ; tâche en sprint non supprimable (FK RESTRICT) ; `recordClosing()` sans validation (052/053) |
| 012 | Authentification | ✅ 2d42b62 | ✅ 918b695 | ✅ | Session + `json_login` sur `/api/login`, `/api/me`, `/api/logout` ; DTO `DeveloperView`. En 013–015 : ajouter les routes publiques à l'access_control. En 017 : la session d'un compte désactivé reste valide (`EquatableInterface` à prévoir). En 060 : firewall stateless dédié au MCP. Pas de CSRF (SameSite=lax + JSON) |
| 013 | Invitations | ✅ d41bb5a | ✅ 8f2ac81 | ✅ | `POST /api/invitations`, `GET /api/invitations/{token}` (public) ; jeton hashé ; `symfony/lock` (LOCK_DSN=flock, `postgresql+advisory://` si multi-serveurs) ; emails via Messenger async → worker `messenger:consume async` requis en dev/prod (sync en test) ; `MAILER_FROM` ; liens via `PublicUrlGenerator` |
| 014 | Création de compte depuis invitation | ✅ bd35b9f | ✅ 5bdfa15 | ✅ | `AvatarStorage`, `DeveloperViewFactory` ; pas de connexion auto après création. En 016 : cache-buster sur l'URL d'avatar ; `avatar` exposé = URL `/api/developers/{id}/avatar` (test 012 ajusté par agent dédié, 4ddaebf) `POST /api/invitations/{token}/accept` (multipart, avatar) |
| 015 | Réinitialisation du mot de passe | ✅ 5ef9973 | ✅ 0d9faa3 | ✅ | Demande traitée en async (message `RequestPasswordReset`) pour un temps de réponse identique ; jeton refusé si le compte est désactivé. La réinitialisation coupe déjà les autres sessions (comparaison du hash par Symfony, test 017) ; 202 systématique (pas d'énumération), jeton à usage unique, expiration 1 h (choix orchestrateur) |
| 016 | Paramètres du compte | ✅ 8f4bbd2 + bb6ce61 (PNG invalide corrigé) | ✅ 9f73338 | ✅ | `PATCH /api/me`, `POST /api/me/avatar`, `GET /api/me/settings` (jeton MCP) ; avatar servi en `no-cache` + ETag |
| 017 | Désactivation / réactivation | ✅ 2e3482c | ✅ 177ea36 | ✅ | `Developer` implémente `EquatableInterface` ; `GET /api/developers` et `/api/developers/assignable` ; en 033 : refuser les comptes désactivés côté service ; Auto-désactivation refusée (choix orchestrateur) ; sessions invalidées immédiatement (aussi après reset du mot de passe) |
| 018 | Gestion des équipes | ✅ 9598456 | ✅ 27b4497 | ✅ | `TeamManagement` + API `/api/teams`. En 026/044 : refuser les équipes archivées pour créer une tâche / démarrer un sprint ; API uniquement (écrans en phase H) ; suppression refusée si sprint OU tâches (choix orchestrateur) |
| 019 | Appartenances aux équipes | ✅ 865987d | ✅ d15280e | ✅ | `TeamMembership` (verrou pessimiste sur l'équipe) ; `GET /api/developers/{id}/teams` inclut les équipes archivées ; `PUT/DELETE /api/teams/{id}/members/{devId}` |
| 020 | Gestion des projets | ✅ a02f863 + 0a05b73 (fixtures 018 à noms distincts) | ✅ 290b74a | ✅ | Nom unique insensible à la casse (choix orchestrateur) ; recherche `?q=` pour l'autocomplétion ; index `LOWER(name)` écrit à la main dans la migration (invisible pour Doctrine → toujours construire la base par migrations). En 026 : réutiliser le projet actif de même nom, refuser un projet archivé |
| 021 | Gestion globale des types | ✅ 55ac008 | ✅ e4a93bf | ✅ | Nom unique (insensible casse) parmi les types non supprimés, contrôlé par le service (choix orchestrateur) |
| 022 | Association types ↔ équipes | ✅ 862ca86 | ✅ 69fbe13 | ✅ | Membres de l'équipe uniquement (403) ; équipe archivée refusée (choix) ; dissociation refusée si tâches de l'équipe (jusqu'à 024) ; dissociation permise sur équipe archivée. En 026 : verrou sur l'équipe avant `isAssociated()` à la création/changement de type |
| 023 | Modification des règles type/équipe | ✅ 578aa0d | ✅ 0444d86 | ✅ | Introduit `ReadyForWork::isReady()` (calcul à la volée, minimal — complété en 037) ; type non associé → pas Ready ; tag pas encore exposé dans l'API (037 : variante batch). DTO JSON avec int/bool stricts = propriétés publiques mutables (sinon coercition silencieuse + dépréciation). Règle story points obligatoires à appliquer à l'entrée en sprint (049/051) |
| 024 | Dissociation avec réaffectation | ✅ 97f84df | ✅ f08a43e | ✅ | `Task::reassignType()` ; périmètre `unfinished` laisse les Done sur l'ancien type (jamais Ready) ; tout-ou-rien. En 025 : verrouiller les équipes par id croissant, auto-associer même les équipes archivées |
| 025 | Suppression globale d'un type avec réaffectation | ✅ 60d546f | ✅ 2c6b581 | ✅ | `GET /api/task-types/{id}/deletion-impact` pour l'avertissement ; DELETE avec `{replacementTaskTypeId}` |
| 026 | Création de tâches | ✅ 22700bc | ✅ 10e087b | ✅ | `POST /api/tasks`, `GET /api/tasks/{id}` ; backlog trié par `backlogPosition` ASC, nouvelle tâche = min − 1 ; `projectName` réutilise le projet actif, refuse l'archivé ; JSON tâche via `TaskViewFactory` (à réutiliser partout, variante batch en 037) |
| 027 | Éditeur riche description / DoD | ✅ 10c0116 + fb43fe8 (assertion `text()` tronquée corrigée) | ✅ 61aa46a | ✅ | `RichTextValidator` (TipTap JSON, liste blanche nœuds/marques, images = pièces jointes de la même tâche/contexte) ; `PATCH /api/tasks/{id}` ; composant Vue `RichTextEditor` |
| 028 | Story points | ✅ ada048d | ✅ c883080 | ✅ | Bug corrigé : 1/3 stocké avec 14 chiffres → type DBAL `RoundTripFloatType` enregistré comme `float` pour tout le projet ; ≥ 0, décimaux libres ; obligatoire seulement à l'entrée en sprint |
| 029 | Pièces jointes | ✅ a5fb89d | ✅ 56a96b7 | ✅ | Confirmation d'anonymisation obligatoire (`anonymized=1`) ; suppression/remplacement → reset des approvals si Ready et hors sprint actif (`ApprovalReset`, seule implémentation, ne flush pas) ; JSON via `AttachmentViewFactory` |
| 030 | Commentaires | ✅ fd9023d | ✅ 3249462 | ✅ | Auteur seul pour modifier/supprimer ; aucun impact sur les approvals ; image = créer le commentaire, uploader, puis PATCH. En 034 : supprimer aussi les fichiers des commentaires. En 067 : méthode MCP sans flag d'anonymisation |
| infra | Isolation des tests par agent (`TEST_TOKEN`) | ✅ e16fdc1 + 828a50e (BootstrapTest adapté) | ✅ 6c44746 | ✅ | Base `app_test<token>`, `var/storage_test<token>`, `var/cache/test<token>`, script `bin/test.ps1` |
| 031 | Règles de réinitialisation des approvals | ✅ e1ca863 | ✅ 1fe92a0 | ✅ | Reset seulement si changement effectif ; `projectId`/`typeId` ajoutés au PATCH (approvals conservés) ; tâche en sprint actif verrouillée (409, seulement si changement effectif). À trancher : pièces jointes directes non verrouillées en sprint actif |
| 032 | Changement d'équipe | ✅ e07f819 | ✅ 58e9d55 | ✅ | `POST /api/tasks/{id}/team` ; interdit en sprint actif ; type à choisir si non associé ; tête du backlog. Ordre des verrous : équipes → tâche → types. Ouvert : déplacer une tâche archivée n'est pas refusé ; tâche supprimée pendant l'attente → 500 au lieu de 404 |
| 033 | Assignations | ✅ c2caaf9 | ✅ b99817f | ✅ | `POST .../assignees/me` (soi-même uniquement), `DELETE .../assignees/{devId}` (n'importe qui) ; toujours passer par `TaskAssignments` (verrou sur la tâche). L'implémenteur a ajouté `InactiveDeveloperException` (acteur désactivé refusé) sans test dédié — à couvrir par les tests de la TASK 073 |
| 034 | Suppression des tâches | ✅ 5c94f9a | ✅ c1f9704 | ✅ | Done → jamais ; sprint actif → 409 ; déjà en sprint → archivage avec commentaire obligatoire ; sinon suppression physique (fichiers compris) ; `archiveComment`/`archivedBy` pas encore exposés dans le JSON (055/056). En 035/039 : exclure `archived_at` non nul |
| 035 | Backlog par équipe | ✅ 35dca86 | ✅ 0bdbacf | ✅ | `GET /api/teams/{id}/backlog` (Done et sprint actif masqués par défaut) ; équipe sélectionnée persistée (`PUT /api/me/selected-team`) |
| 036 | Réordonnancement du backlog | ✅ 9bae930 | ✅ b25fd97 | ✅ | `PUT /api/tasks/{id}/backlog-position` (top/bottom/before/after) ; ordre relatif des autres tâches préservé ; refus en sprint actif |
| 037 | Calcul Ready for work complet | ✅ e05795b | ✅ e794cf9 | ✅ | Variante batch `evaluateMany()` ; créateur jamais compté même en données brutes |
| 038 | Actions d'approbation | ✅ 210030b | ✅ 9248d8b | ✅ | `POST/DELETE /api/tasks/{id}/approval` ; créateur refusé ; tâche archivée refusée (choix) |
| 039 | Kanban par équipe et sprint actif | ✅ eeaa79c | ✅ 426e956 | ✅ | `GET /api/teams/{id}/kanban` (filtres project/type/assignee/team/status répétables, 422 si invalide) ; `TaskViewFactory::createMany()` (batch) ; client `frontend/src/api/kanban.ts`. Query string parsée à la main (paramètres répétés), comme `SelectedTeamController`. Pas encore de vue Vue (phase H) |
| 040 | Transitions de statut | ✅ 38a17cf | ✅ 278846a | ✅ | `PUT /api/tasks/{id}/status` (`TaskStatusTransition` : verrou équipe puis tâche ; auto-assignation via `TaskAssignments::assignSelf`) ; 409 si bloquée / transition interdite / réouverture hors sprint actif ; 403 acteur désactivé (choix implémenteur). Corps lu par `toArray()` pour le 422 `{"error"}`. À corriger : `TaskBacklogPositionController` attrape `\JsonException` au lieu de l'exception HttpFoundation → JSON malformé = 400 au lieu de 422 |
| 041 | Blocage des tâches | ✅ 9142d7b | ✅ 2fe2226 | ✅ | `POST /api/tasks/{id}/block` (`TaskBlocking` : verrou équipe puis tâche ; refus dans l'ordre commentaire vide → 422, Done / hors sprint actif / déjà bloquée → 409 ; acteur détaché remplacé par l'instance gérée). Nouvelles exceptions `DoneTaskCannotBeBlockedException`, `TaskNotInActiveSprintException`. `ReadyForWork` et `TaskStatusTransition` géraient déjà le blocage. 6 tests défectueux corrigés après validation (d6f3359) : lecture avant login (401) et développeurs détachés après `clear()` |
| 042 | Déblocage des tâches | ✅ f7b2cee | ✅ 7098de4 | ✅ | `POST /api/tasks/{id}/unblock` (`TaskUnblocking` : verrou tâche ; body optionnel `{"assignment": null\|"self"\|"replace_first"}`, 422 si invalide) ; 409 `task_not_blocked`, 409 `assignment_choice_required` + `options` (`["self","replace_first"]`, ou `["self"]` sans assigné) ; 403 acteur désactivé (choix implémenteur). Non-assigné : `assignSelf`, ou `unassign` du 1er assigné puis `assignSelf` (flush séparés via `TaskAssignments`) ; choix ignoré pour un assigné. Enum `UnblockAssignment`, `UnblockAssignmentRequiredException::getOptions()` |
| 043 | Restrictions des tâches bloquées | ✅ 1cdbe75 | ✅ e5ea21f + dfd505f | ✅ | Tâche bloquée : `TaskAssignments::assignSelf()`/`unassign()` lèvent `BlockedTaskAssignmentChangeException` (409) si changement effectif (no-op toujours 200, comme 031) ; vérif sous verrou de la tâche (transaction DBAL explicite, plus `wrapInTransaction()`). Le déblocage (042) passe par `assignSelfToUnblock()`/`unassignToUnblock()` (`@internal`, réservés à `TaskUnblocking`). Statut : déjà refusé (040). Commentaires et PJ via commentaire autorisés ; édition = verrou sprint seul (031) ; blocage conservé après clôture du sprint, en backlog et sprints suivants. Point ouvert : les PJ ajoutées directement (`POST /api/tasks/{id}/attachments`) restent autorisées sur une tâche bloquée (comme en sprint actif, cf. 031) — à trancher |
| 044 | Sélection de l'équipe pour les sprints | ✅ 9cf1765 | ✅ a5202b7 | ✅ | `GET /api/sprints/team-options` (`SprintTeamSelection::options()`) : équipes actives, celles du développeur d'abord (`member`), puis les autres, par nom puis id ; `hasActiveSprint` par équipe ; aucune présélection (indépendant de l'équipe sélectionnée du backlog). `SprintTeamSelection::select()` refuse inconnue/archivée (`InvalidSprintTeamException`) et sprint actif existant (`TeamHasActiveSprintException`), à réutiliser en 050 — sans verrou : 050 doit verrouiller la ligne d'équipe (index unique partiel en dernier recours). Frontend : `api/sprints.ts`, `components/sprint/SprintTeamSelect.vue` (placeholder, groupes « My teams »/« Other teams », équipe avec sprint actif désactivée) |
| 045 | Sélection des tâches d'un sprint | ✅ 9c6b05f | ✅ 4acd827 | ✅ | `POST /api/teams/{id}/sprint-selection` `{"boundTaskId"}` → `{"team", "items"}` (JSON tâche via `TaskViewFactory::createMany()`). Règle pure `App\Domain\Sprint\SprintSelectionBound::select()` (du haut du backlog jusqu'à la borne incluse, arrêt avant la 1re tâche non Ready) ; `SprintTaskSelection::select(teamId, boundTaskId)` : équipe vérifiée par `SprintTeamSelection::select()` (inconnue 404, archivée 422, sprint actif 409), candidats = `Backlog::forTeam()` options par défaut (Done/archivées exclues, ne bloquent pas la sélection) ; borne hors backlog → `InvalidSprintSelectionBoundException` (422), sélection vide → `EmptySprintSelectionException` (422). Story points non vérifiés (049). Lecture seule, sans verrou : 049/050 doivent tout revérifier au démarrage. Frontend : `selectSprintTasks()` (`api/sprints.ts`), `components/sprint/selectionBound.ts` (`selectUpTo`, miroir client), `SprintTaskSelection.vue` (clic = borne, ↑/↓ émettent `move` pour `moveBacklogTask`, nouvelles items = sélection réinitialisée, Continue désactivé si vide). Attention Windows : fichiers ne différant que par la casse interdits (collision de specs rencontrée) |
| 046–077 | Phases E à H | | | ⬜ | |

## Journal

- 2026-11-02 : initialisation du suivi, décisions techniques validées.
- 2026-11-02 : TASK 001 et 002 terminées — suite complète verte (55 tests). Pause pour validation avant 003.
- 2026-11-02 : TASK 003 et 004 terminées — suite complète verte (118 tests). Un test 004 corrigé par un agent dédié (89e7890). Pause pour validation avant 005.
- 2026-11-02 : TASK 005 et 006 terminées — suite complète verte (211 tests). Règle « type utilisé par des tâches non supprimable » ajoutée en suivi (tests af83b54, impl. 7ce6da0). Pause pour validation avant 007.
- 2026-11-02 : TASK 007 et 008 terminées — suite complète verte (276 tests). Pause pour validation avant 009.
- 2026-11-02 : TASK 009 et 010 terminées — suite complète verte (329 tests). Pause pour validation avant 011.
- 2026-11-02 : TASK 011 et 012 terminées (phase A complète) — suite complète verte (392 tests). Pause pour validation avant 013.
- 2026-11-02 : TASK 013 et 014 terminées — suite complète verte (454 tests). Test 012 ajusté (avatar = URL, 4ddaebf). Pause pour validation avant 015.
- 2026-11-02 : TASK 015 et 016 terminées — suite complète verte (518 tests). Fixture PNG invalide d'un test 016 corrigée par agent dédié (bb6ce61). Pause pour validation avant 017.
- 2026-11-02 : interruption (limite d'usage) pendant l'écriture des tests 017/018, agents relancés.
- 2026-11-02 : TASK 017 et 018 terminées — suite complète verte (597 tests). Pause pour validation avant 019.
- 2026-11-02 : TASK 019 et 020 terminées — suite complète verte (715 tests). Fixtures 018 adaptées à l'unicité des noms de projet (0a05b73). Pause pour validation avant 021.
- 2026-11-02 : TASK 021 et 022 terminées — suite complète verte (799 tests). Pause pour validation avant 023.
- 2026-11-02 : TASK 023 (+ `ReadyForWork` minimal) et 024 terminées — suite complète verte (874 tests). Pause pour validation avant 025.
- 2026-11-02 : TASK 025 et 026 terminées (phase B complète) — suite complète verte (969 tests). Ordre des verrous unifié (équipes puis types). Pause pour validation avant 027.
- 2026-11-03 : passage à 4 tasks par lot et 4 subagents max. TASK 027 à 030 terminées — PHP 1299 tests verts, frontend 31 tests verts. Test frontend 027 corrigé (fb43fe8). Risque relevé : des agents en parallèle partagent la base de test et `var/storage_test` → échecs intermittents possibles quand plusieurs suites tournent en même temps. Pause pour validation avant 031.
- 2026-11-03 : isolation des tests par agent (`TEST_TOKEN`, `bin/test.ps1`) mise en place et vérifiée en parallèle. TASK 031 à 034 terminées (phase C : 026–034 faites) — PHP 1505 tests verts, frontend 31 verts. Pause pour validation avant 035.

- 2026-11-03 : TASK 035 à 038 terminées ; tests 039 à 042 écrits. Orchestration passée aux subagents Haiku. TASK 039 implémentée (426e956) — 039 : 27 tests verts, frontend 51 verts ; suite PHP 1835 tests, seuls échouent les tests 040–042 (non implémentées).
- 2026-11-03 : TASK 040 implémentée (278846a) — 69 tests 040 verts ; suite PHP 1835 tests, seuls échouent les tests 041–042.
- 2026-11-03 : TASK 041 implémentée (2fe2226) et tests corrigés (d6f3359), mergée dans master (065de92) — 36 tests 041 verts ; 75 tests 041–042 verts sur l'état fusionné avec TASK 042.
- 2026-11-03 : TASK 042 implémentée (7098de4), mergée dans master — 39 tests 042 verts.
- 2026-11-03 : TASK 043 implémentée (e5ea21f, tests 1cdbe75) ; adaptation de `TaskUnblocking` (042) pour qu'il change les assignés d'une tâche bloquée (dfd505f) — 23 tests 043 verts ; suite PHP complète verte (1872 tests) sur l'état fusionné avec 041, 042 et 044.
- 2026-11-04 : TASK 045 terminée (tests 9c6b05f, impl. 4acd827), mergée dans master — 31 tests PHP 045 verts ; suite PHP complète verte (1903 tests), frontend 76 tests verts, `vue-tsc` OK.

## Conventions à transmettre aux agents suivants

- Dates : `#[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]`, createdAt/updatedAt via constructeur + `#[ORM\PreUpdate]`.
- Services récupérés dans les tests via `static::getContainer()` : alias public `test.<FQCN>` sous `when@test` dans `config/services.yaml`.
- Emails normalisés (trim + lowercase) dans le constructeur de `Developer`.
- Migrations : `make:migration` génère un diff global → deux implémenteurs ne doivent jamais créer de migration en même temps.
- Tests des agents : `pwsh bin/test.ps1 -Token _<id> [args]` (base/cache/stockage isolés), nettoyage `-Drop` ; `make:migration` toujours un agent à la fois (base dev partagée).
- `git add` uniquement sur des chemins explicites (agents concurrents dans le même checkout).
- Worker `php bin/console messenger:consume async` requis en dev/prod : emails et demandes de réinitialisation (transport `sync://` en test).
- Tokens publics (invitation, reset) : `InvitationToken::{generate,hash}`, stockage sha256, verrou + `FOR UPDATE` à la consommation.
- Ordre des verrous : lignes d'équipe d'abord (id croissant, `TeamRepository::lockByIds()`), puis lignes de type (FOR UPDATE / FOR SHARE) — évite les interblocages.
- Réponses développeur : `DeveloperViewFactory` (avatar = URL `/api/developers/{id}/avatar`) ; jeton MCP exposé uniquement dans `GET /api/me/settings`.
