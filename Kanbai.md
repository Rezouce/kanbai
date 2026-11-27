# Spécifications techniques — Application interne de gestion des tâches

## 1. Objectif et règles générales

Développer une application web interne de gestion de tâches, inspirée de Kanboard, destinée aux développeurs de l'entreprise.

L'application doit permettre de gérer les équipes, projets, types de tâches, backlogs, sprints, tableaux Kanban, validations, blocages et historiques.

Elle doit également exposer un serveur MCP permettant à des agents IA de consulter et de traiter des tâches au nom d'un développeur.

### Principes d'architecture

- Application accessible uniquement depuis le réseau interne de l'entreprise (intranet/VPN).
- Interface desktop uniquement.
- Tous les développeurs ont les mêmes droits fonctionnels, sans système de rôles complexe.
- Les restrictions d'accès sont des règles métier, pas des permissions administratives.
- Toutes les dates et heures sont enregistrées avec une précision suffisante pour conserver les événements exacts.
- Les suppressions et archivages doivent respecter les règles de conservation des historiques.
- Les opérations métier doivent être réalisées côté serveur et validées côté backend. Le frontend ne doit jamais être considéré comme une source d'autorité.
- Les opérations susceptibles d'être exécutées simultanément doivent être protégées contre les incohérences et les doubles traitements.
- Les identifiants internes doivent être utilisés dans les échanges API/MCP plutôt que les noms.
- Les champs de texte riche doivent utiliser un format structuré cohérent entre l'interface et le MCP.
- Les pièces jointes et images sont stockées et référencées séparément du contenu textuel.

### Découpage du travail

Chaque tâche ci-dessous représente un livrable indépendant autant que possible. Les agents doivent respecter les limites de modules indiquées et ne pas modifier les modules appartenant à d'autres tâches sans coordination.

---

# 2. Socle technique et modèle de données

## TASK 001 — Initialiser le projet et l'architecture applicative

**Description**

Créer le socle technique de l'application : frontend, backend, base de données, configuration des environnements et conventions de développement.

L'architecture doit séparer clairement :
- les modèles de données ;
- les règles métier ;
- les services applicatifs ;
- les API ;
- l'interface utilisateur ;
- le serveur MCP.

Prévoir un environnement de développement local et une configuration de déploiement sur le réseau interne.

**DoD**
- L'application démarre localement avec une procédure documentée.
- Le frontend et le backend communiquent correctement.
- La connexion à la base de données fonctionne.
- Les migrations de base de données sont opérationnelles.
- Les variables de configuration sensibles ne sont pas versionnées.
- Une architecture modulaire documentée est disponible.
- Un test automatisé valide le démarrage et la connexion à la base de données.

## TASK 002 — Créer le modèle de données des développeurs

**Description**

Créer le modèle développeur avec :
- ID ;
- adresse email unique ;
- nom ;
- mot de passe hashé ;
- avatar ;
- statut actif/désactivé ;
- jeton MCP personnel ;
- dates de création et de modification.

L'adresse email est immuable après création.

Le jeton MCP est généré automatiquement à la création du compte et reste consultable dans les paramètres du développeur.

**DoD**
- Chaque développeur possède un identifiant unique.
- Deux comptes ne peuvent pas partager une adresse email.
- Le mot de passe n'est jamais stocké en clair.
- Le jeton MCP est généré automatiquement.
- Le jeton est suffisamment aléatoire pour éviter les collisions et les devinettes.
- Le jeton est consultable par son propriétaire depuis son compte.
- L'adresse email ne peut pas être modifiée.
- Les avatars sont référencés de façon à ce que leur remplacement soit visible partout, y compris dans les historiques.

## TASK 003 — Créer le modèle des équipes et des appartenances

**Description**

Créer les équipes et leur relation plusieurs-à-plusieurs avec les développeurs.

Un développeur peut appartenir à plusieurs équipes. L'appartenance est informative et ne limite pas l'accès aux tâches ou aux sprints dans l'interface.

**DoD**
- Une équipe possède un ID, un nom et un état actif/archivé.
- Un développeur peut appartenir à plusieurs équipes.
- Une équipe peut avoir plusieurs développeurs.
- Les appartenances peuvent être ajoutées et retirées.
- Les relations restent conservées lorsque le compte d'un développeur est désactivé.
- Les relations restent conservées lorsqu'une équipe est archivée.

## TASK 004 — Créer le modèle des projets

**Description**

Créer le modèle projet.

Un projet contient uniquement :
- un ID ;
- un nom ;
- une URL facultative ;
- un état actif/archivé.

Les projets sont indépendants des équipes : n'importe quelle équipe peut travailler sur n'importe quel projet.

**DoD**
- Chaque projet possède un ID unique.
- Le nom est obligatoire.
- L'URL est facultative.
- Plusieurs équipes peuvent avoir des tâches associées au même projet.
- Les projets peuvent être archivés et réactivés.
- Un projet ne peut pas être supprimé physiquement s'il est référencé par des tâches.

## TASK 005 — Créer le modèle des types de tâches

**Description**

Créer un modèle de type de tâche global, partageable entre plusieurs équipes.

Précharger les types suivants :
- Feature development
- Bugfix
- Technical debt
- Documentation
- Domain support
- Technical support
- Migration
- Deployment

La liste doit rester extensible.

**DoD**
- Chaque type possède un ID et un nom.
- Les types peuvent être créés et renommés.
- Les types peuvent être associés à plusieurs équipes.
- Un type ne peut pas être supprimé tant qu'il est associé à une équipe.
- Un type ne peut être supprimé qu'après réaffectation de toutes ses tâches et dissociation de toutes les équipes.

## TASK 006 — Créer le modèle des tâches

**Description**

Créer le modèle principal d'une tâche.

Champs :
- ID ;
- titre ;
- description riche facultative ;
- DoD riche facultatif ;
- projet ;
- équipe ;
- type ;
- story points estimés facultatifs ;
- statut ;
- position dans le backlog ;
- état de blocage ;
- créateur ;
- dates de création et de modification ;
- date éventuelle d'archivage.

Le statut initial est `To do`.

Une tâche appartient obligatoirement à un projet, une équipe et un type.

**DoD**
- Une tâche ne peut pas être créée sans titre, projet, équipe et type.
- La description peut être vide.
- Le DoD peut être vide dans l'interface.
- Le statut initial est automatiquement `To do`.
- Une tâche est associée à une seule équipe, un seul projet et un seul type.
- Une tâche peut avoir plusieurs assignés.
- Une tâche peut être associée à plusieurs sprints au fil du temps.
- Le modèle permet de distinguer une tâche supprimée définitivement d'une tâche archivée.
- Les règles de validation sont exécutées côté backend.

## TASK 007 — Créer le modèle des règles type/équipe

**Description**

Chaque association entre un type et une équipe possède ses propres règles :
- nombre minimal d'approvals requis ;
- story points obligatoires ou non.

Valeurs par défaut :
- 2 approvals requis ;
- story points obligatoires.

**DoD**
- Une association type/équipe possède un enregistrement de configuration.
- Le nombre d'approvals est un entier supérieur ou égal à zéro.
- Le caractère obligatoire des story points est un booléen.
- Les règles sont indépendantes pour chaque couple type/équipe.
- Une association nouvellement créée reçoit les valeurs par défaut.
- Les règles peuvent être modifiées par n'importe quel développeur.

## TASK 008 — Créer les modèles des commentaires et pièces jointes

**Description**

Créer les structures permettant d'ajouter des commentaires et des fichiers aux tâches.

Les commentaires possèdent un auteur, un contenu riche, des pièces jointes éventuelles et une date de création.

Les fichiers peuvent être associés à une description, un DoD ou un commentaire.

**DoD**
- Les commentaires sont associés à une tâche.
- Les commentaires conservent leur auteur et leur date de création.
- Les commentaires peuvent contenir du texte riche, des images et des fichiers.
- Les pièces jointes peuvent être référencées depuis plusieurs contextes uniquement si cette réutilisation est explicitement prise en charge.
- La suppression d'un commentaire supprime définitivement ses pièces jointes et images associées.
- Le stockage accepte les formats de fichiers sans liste blanche métier.
- Aucune limite de taille applicative arbitraire n'est imposée ; les limites éventuelles dépendent du serveur.

## TASK 009 — Créer le modèle des approvals

**Description**

Créer le système d'approbation des tâches.

Un approval est associé à une tâche et à un développeur.

Le créateur de la tâche ne peut jamais être comptabilisé parmi les approbateurs.

**DoD**
- Un développeur ne peut approuver une même tâche qu'une seule fois.
- Le créateur ne peut pas approuver sa propre tâche.
- Un développeur peut retirer son propre approval.
- Un compte désactivé conserve ses approvals.
- Les approvals d'un compte désactivé continuent à être comptabilisés.
- Les approvals sont indépendants des commentaires.

## TASK 010 — Créer le modèle des blocages

**Description**

Créer un historique de blocages permettant de conserver tous les cycles de blocage et de déblocage d'une tâche.

Chaque événement contient :
- l'auteur du blocage ;
- le commentaire obligatoire ;
- la date et l'heure de blocage ;
- l'auteur du déblocage ;
- la date et l'heure de déblocage.

**DoD**
- Une tâche peut avoir plusieurs cycles de blocage.
- Chaque blocage possède un commentaire obligatoire.
- Chaque événement conserve les auteurs et horodatages.
- Le blocage courant est identifiable sans perdre les événements précédents.
- Le blocage est indépendant du statut To do / In progress / Done.
- Le blocage peut persister entre plusieurs sprints.

## TASK 011 — Créer les modèles des sprints et des occurrences de tâches

**Description**

Un sprint appartient à une équipe et contient des occurrences de tâches.

Une tâche peut participer à plusieurs sprints successifs. Les informations propres à chaque participation doivent être conservées indépendamment.

Le modèle d'occurrence doit notamment permettre de stocker :
- statut au début du sprint ;
- statut à la fin du sprint ;
- story points prévus initialement ;
- total de story points initial ;
- statut attendu ;
- story points réalisés ;
- story points restants révisés ;
- commentaires de clôture ;
- indication de tâche planifiée ou ajoutée en cours de sprint.

**DoD**
- Un sprint appartient à une seule équipe.
- Un sprint peut contenir des tâches de plusieurs projets.
- Une tâche peut apparaître dans plusieurs sprints.
- Chaque participation est représentée par une occurrence distincte.
- Les données historiques d'une occurrence ne sont pas écrasées par les modifications ultérieures de la tâche.
- Le modèle permet d'identifier les tâches ajoutées après le démarrage du sprint.
- Le modèle permet de conserver les statuts et story points de chaque participation.

---

# 3. Authentification et comptes développeurs

## TASK 012 — Implémenter l'authentification

**Description**

Implémenter la connexion par email et mot de passe.

**DoD**
- Un développeur actif peut se connecter.
- Un compte désactivé ne peut pas se connecter.
- Les identifiants incorrects sont refusés.
- Les mots de passe sont hashés avec un algorithme adapté.
- Les sessions sont sécurisées.
- Les routes applicatives nécessitant une authentification sont protégées.

## TASK 013 — Implémenter l'invitation d'un développeur

**Description**

Tout développeur existant peut inviter une personne en saisissant son adresse email.

Un email contenant un lien de création de compte est envoyé.

Les invitations restent valides jusqu'à leur utilisation. Une nouvelle invitation à une adresse déjà invitée remplace et invalide l'ancien lien.

**DoD**
- Une invitation peut être créée par un développeur connecté.
- L'adresse email correspondant à un compte existant est refusée.
- Une invitation déjà en attente peut être renvoyée.
- Le renvoi invalide l'ancien lien.
- Une invitation n'expire pas automatiquement.
- L'invitation permet d'accéder à une page de création de compte.
- L'adresse email invitée ne peut pas être remplacée par une autre lors de la création.
- Un lien déjà utilisé ou invalidé ne peut plus être utilisé.

## TASK 014 — Implémenter la création de compte depuis une invitation

**Description**

La personne invitée renseigne :
- nom ;
- mot de passe ;
- avatar.

Le compte est créé et le jeton MCP est généré automatiquement.

**DoD**
- La création n'est possible qu'avec une invitation valide.
- Le nom est obligatoire.
- Le mot de passe est obligatoire.
- L'avatar est pris en charge.
- Le compte est activé après création.
- Le jeton MCP est généré automatiquement.
- L'invitation est marquée comme consommée.
- Le lien ne peut pas être réutilisé.

## TASK 015 — Implémenter la réinitialisation du mot de passe

**Description**

Permettre à un développeur d'obtenir un lien de réinitialisation de mot de passe par email.

Aucune modification directe du mot de passe depuis les paramètres du compte n'est prévue.

**DoD**
- Un email de réinitialisation peut être demandé.
- Le lien est utilisable une seule fois.
- Le mot de passe est remplacé après validation du lien.
- L'ancien mot de passe ne permet plus de se connecter.
- Aucun endpoint de changement direct de mot de passe n'est exposé dans les paramètres.

## TASK 016 — Implémenter les paramètres du compte

**Description**

Permettre à un développeur de modifier son nom et son avatar.

L'adresse email et le jeton MCP ne sont pas modifiables.

**DoD**
- Le nom peut être modifié.
- L'avatar peut être remplacé.
- Le nouvel avatar apparaît partout, y compris dans les historiques.
- L'adresse email est en lecture seule.
- Le jeton MCP est visible en lecture seule.

## TASK 017 — Implémenter la désactivation et la réactivation des comptes

**Description**

Tout développeur peut désactiver un compte ou réactiver un compte désactivé.

La désactivation ne supprime aucune relation métier.

**DoD**
- Tout développeur peut désactiver un autre compte.
- Tout développeur peut réactiver un compte désactivé.
- La désactivation invalide immédiatement les sessions existantes.
- La désactivation invalide le jeton MCP.
- Les appartenances aux équipes sont conservées.
- Les assignations sont conservées.
- Les approvals sont conservés et continuent de compter.
- Le développeur désactivé n'est plus proposé dans les listes de nouvelles assignations.
- Son nom et son avatar restent visibles dans les historiques.
- La réactivation restaure l'accès au compte et au MCP.
- Les anciennes appartenances, assignations et approvals sont conservés.

---

# 4. Gestion des équipes, projets et types

## TASK 018 — Implémenter la gestion des équipes

**Description**

Créer les écrans et opérations permettant de créer, renommer, archiver et réactiver une équipe.

**DoD**
- Tout développeur peut créer une équipe.
- Tout développeur peut renommer une équipe.
- Une équipe peut être supprimée uniquement si elle n'a jamais eu de sprint associé.
- Une équipe peut être archivée uniquement si elle a déjà eu au moins un sprint associé.
- L'archivage est logique : aucune tâche ni donnée n'est supprimée.
- Les tâches d'une équipe archivée restent consultables et modifiables.
- L'équipe archivée reste visible dans les historiques.
- Une équipe archivée n'est plus proposée pour créer des tâches ou démarrer un sprint.
- Tout développeur peut réactiver une équipe.
- L'archivage n'entraîne aucune suppression en cascade.

Note (TASK 127, décision, voir §15) : la règle d'archivage ci-dessus est élargie. Une équipe sans sprint mais à laquelle des tâches (archivées comprises) sont rattachées ne peut pas être supprimée ; elle peut donc être archivée. L'archivage n'est refusé (409) que pour une équipe sans sprint ni tâche, qui se supprime. Tests : TeamManagementTest, TeamApiTest, TeamManagementActionsConsistencyTest.

## TASK 019 — Implémenter la gestion des appartenances aux équipes

**Description**

Permettre à tout développeur de modifier les appartenances de n'importe quel développeur à n'importe quelle équipe.

**DoD**
- Un développeur peut être ajouté à une équipe.
- Un développeur peut être retiré d'une équipe.
- Tout utilisateur peut effectuer ces opérations.
- Un développeur peut appartenir à plusieurs équipes.
- Le retrait d'une équipe ne modifie aucune tâche, assignation ou historique.

## TASK 020 — Implémenter la gestion des projets

**Description**

Créer les écrans et opérations de création, renommage, archivage et réactivation des projets.

La saisie d'un nom de projet dans l'interface doit proposer les projets existants en autocomplétion. Un nouveau nom crée un nouveau projet.

**DoD**
- Tout développeur peut créer un projet.
- Tout développeur peut renommer un projet.
- Tout développeur peut modifier son URL facultative.
- Un projet sans tâche associée peut être supprimé.
- Un projet associé à des tâches ne peut pas être supprimé.
- Un projet associé à des tâches peut être archivé.
- Tout développeur peut réactiver un projet archivé.
- Les projets archivés ne sont pas proposés pour les nouvelles tâches.
- Les projets restent visibles dans les historiques.

## TASK 021 — Implémenter la gestion globale des types

**Description**

Créer les écrans de création, renommage et suppression globale des types.

**DoD**
- Tout développeur peut créer un type.
- Tout développeur peut renommer un type.
- Un type ne peut pas être supprimé tant qu'il est associé à une équipe.
- La suppression globale fait un soft delete.
- La suppression globale nécessite de réassocier toutes les tâches à un autre type.
- La suppression globale nécessite de dissocier le type de toutes les équipes.
- La suppression est définitive.
- L'historique des sprints conserve le type original.

## TASK 022 — Implémenter l'association des types aux équipes

**Description**

Permettre aux développeurs membres d'une équipe d'associer ou dissocier des types à cette équipe.

Un type peut être partagé entre plusieurs équipes.

**DoD**
- Seul un membre de l'équipe peut associer un type à cette équipe.
- Seul un membre de l'équipe peut dissocier un type de cette équipe.
- Une association rend immédiatement le type disponible.
- Chaque association crée ses propres règles de configuration.
- Les valeurs par défaut sont 2 approvals et story points obligatoires.

## TASK 023 — Implémenter la modification des règles type/équipe

**Description**

Permettre à tout développeur de modifier le nombre d'approvals requis et le caractère obligatoire des story points.

Les nouvelles règles s'appliquent immédiatement aux tâches existantes.

**DoD**
- Tout développeur peut modifier les règles.
- Le nombre d'approvals peut être 0.
- Une diminution du nombre requis peut rendre automatiquement une tâche Ready for work.
- Une augmentation peut retirer automatiquement Ready for work si les approvals sont insuffisants.
- Les approvals existants ne sont pas supprimés.
- Si les story points deviennent obligatoires, les tâches concernées dans le backlog doivent en avoir avant d'être ajoutées à un sprint.
- Les tâches déjà présentes dans un sprint actif sans story points restent dans le sprint.
- Les règles sont toujours vérifiées lors d'une nouvelle entrée dans un sprint, y compris en cours de sprint.

## TASK 024 — Implémenter la dissociation d'un type d'une équipe

**Description**

Lorsqu'un type est dissocié d'une équipe, les tâches qui l'utilisent doivent être réaffectées à un autre type déjà associé à cette équipe.

L'utilisateur doit choisir le périmètre de réaffectation :
- toutes les tâches ;
- uniquement les tâches non terminées (To do et In progress).

**DoD**
- La dissociation est refusée si aucune réaffectation n'est définie alors que des tâches utilisent le type.
- Le type de remplacement doit être associé à l'équipe.
- Le périmètre de réaffectation est choisi explicitement.
- Les tâches Done peuvent rester sur l'ancien type uniquement si le périmètre choisi les exclut
- L'historique des sprints conserve le type d'origine.
- Les nouvelles règles du type de remplacement s'appliquent immédiatement.
- Les approvals existants sont conservés et réévalués selon les nouvelles règles.

## TASK 025 — Implémenter la suppression globale d'un type avec réaffectation

**Description**

Permettre de supprimer un type globalement après réaffectation de toutes les tâches, y compris Done.

Si le type de remplacement n'est pas associé à certaines équipes concernées, il doit y être associé automatiquement.

**DoD**
- L'utilisateur est averti que toutes les tâches seront affectées.
- Toutes les tâches sont réaffectées, sans exception.
- Le type de remplacement est associé automatiquement aux équipes manquantes.
- Les règles du couple type/équipe de remplacement s'appliquent immédiatement.
- Les approvals existants sont conservés et réévalués.
- Les historiques de sprint conservent le type d'origine.
- Le type supprimé est réellement supprimé du catalogue actif.

Note (TASK 129, décision par défaut à valider par le responsable produit) : la suppression globale d'un type dissocie implicitement le type de toutes les équipes, dans la même transaction. Quand un remplacement est choisi, l'association automatique du remplacement aux équipes qui ne l'ont pas (TASK 025) prime sur la dissociation préalable exigée par TASK 021. Sans remplacement, la suppression était refusée tant que le type était associé à une équipe (TASK 021) ; TASK 169 a levé cette règle (voir ci-dessous). Tests : TaskTypeGlobalDeletionDissociationRuleTest.

---

# 5. Gestion des tâches

## TASK 026 — Implémenter la création de tâches dans l'interface

**Description**

Permettre de créer une tâche depuis le backlog.

Champs obligatoires :
- titre ;
- projet ;
- équipe ;
- type.

Champs facultatifs :
- description riche ;
- DoD riche ;
- story points estimés.

Les assignés ne sont pas requis à la création.

**DoD**
- La création est impossible sans titre, projet, équipe et type.
- Le projet doit être existant ou créé via l'autocomplétion de l'interface.
- Le type doit être associé à l'équipe sélectionnée.
- La description peut être vide.
- Le DoD peut être vide.
- Le statut initial est To do.
- La tâche est placée en première position du backlog de son équipe.
- La création est attribuée au développeur connecté.
- Les règles d'approvals du couple type/équipe sont appliquées immédiatement.
- Si le nombre d'approvals requis est 0, la tâche est automatiquement Ready for work.

## TASK 027 — Implémenter l'éditeur riche de description et de DoD

**Description**

La description et le DoD utilisent les mêmes capacités d'édition :
- texte ;
- mise en forme ;
- images intégrées ;
- pièces jointes.

Le DoD décrit idéalement les moyens permettant à un agent IA de vérifier qu'une tâche est correctement réalisée.

Le DoD est facultatif dans l'interface et visible uniquement dans le détail de la tâche.

**DoD**
- La description accepte du contenu riche.
- Le DoD accepte du contenu riche.
- Les deux champs peuvent contenir des images et pièces jointes.
- Le DoD est visible dans le détail de la tâche.
- Le DoD n'apparaît pas directement sur la carte Kanban.
- Le DoD n'est pas inclus dans l'affichage HTML de réunion manager.
- Les contenus sont conservés correctement après sauvegarde et rechargement.
- Les images intégrées sont référencées sans perte du contenu structuré.

## TASK 028 — Implémenter les story points des tâches

**Description**

Gérer les story points estimés totaux d'une tâche.

La valeur est un nombre positif ou nul, sans contrainte de pas de 0,5 ou de précision métier supplémentaire.

**DoD**
- Les story points peuvent être laissés vides si les règles type/équipe l'autorisent.
- La valeur 0 est autorisée.
- Les valeurs négatives sont refusées.
- Les valeurs décimales sont acceptées.
- Aucun incrément imposé n'est appliqué.
- Les règles type/équipe déterminent si la valeur est obligatoire.

## TASK 029 — Implémenter la gestion des pièces jointes

**Description**

Permettre d'ajouter, supprimer et remplacer les pièces jointes directement sur une tâche.

Avant tout ajout d'image ou de fichier via l'interface, demander à l'utilisateur de confirmer que le contenu est anonymisé.

Si la réponse est non, refuser l'ajout.

**DoD**
- Les pièces jointes peuvent être ajoutées à une tâche.
- Les pièces jointes peuvent être supprimées ou remplacées selon les règles de modification de la tâche.
- La confirmation d'anonymisation est obligatoire dans l'interface pour chaque ajout.
- Une réponse négative empêche l'ajout.
- Aucun traitement automatique d'anonymisation n'est effectué.
- Les formats de fichiers ne sont pas limités par l'application.
- Les limites de taille dépendent du serveur.
- L'ajout direct d'une pièce jointe ne réinitialise pas les approvals.
- La suppression ou le remplacement d'une pièce jointe réinitialise les approvals si la tâche est Ready for work dans le backlog.
- L'ajout d'une pièce jointe via un commentaire ne réinitialise pas les approvals.

## TASK 030 — Implémenter les commentaires

**Description**

Permettre à tout développeur d'ajouter un commentaire à tout moment, y compris sur une tâche bloquée.

Un commentaire possède les mêmes capacités de contenu riche que la description.

**DoD**
- Tout développeur peut commenter une tâche.
- Les commentaires acceptent du texte riche, des images et des fichiers.
- Un commentaire n'a aucun impact sur les approvals.
- Seul l'auteur peut modifier son commentaire.
- Seul l'auteur peut supprimer son commentaire.
- La suppression supprime définitivement les images et pièces jointes associées.
- Les commentaires restent consultables dans l'historique de la tâche.
- Les commentaires peuvent être ajoutés même lorsque la tâche est bloquée ou dans un sprint actif.

## TASK 031 — Implémenter les règles de réinitialisation des approvals

**Description**

Toute modification d'une tâche Ready for work dans le backlog réinitialise ses approvals, à l'exception des opérations explicitement exclues.

Les changements de projet, équipe, type ou assignés conservent les approvals.

**DoD**
- Une modification du titre réinitialise les approvals.
- Une modification de la description réinitialise les approvals.
- Une modification du DoD réinitialise les approvals.
- Une modification des story points réinitialise les approvals.
- Une suppression ou un remplacement de pièce jointe directe réinitialise les approvals.
- L'ajout d'une pièce jointe directe ne réinitialise pas les approvals.
- L'ajout d'un commentaire et de ses pièces jointes ne réinitialise pas les approvals.
- Un changement de projet conserve les approvals.
- Un changement d'équipe conserve les approvals et les réévalue.
- Un changement de type conserve les approvals et les réévalue.
- Un changement des assignés conserve les approvals.
- Une tâche dans un sprint actif ne peut pas être modifiée librement et ne déclenche pas ces règles de modification.

## TASK 032 — Implémenter le changement d'équipe d'une tâche

**Description**

Une tâche peut changer d'équipe lorsqu'elle est dans le backlog.

Le changement d'équipe est interdit lorsqu'elle appartient à un sprint en cours.

**DoD**
- Une tâche en sprint actif ne peut pas changer d'équipe.
- Une tâche en backlog peut changer d'équipe.
- Si le type n'est pas associé à la nouvelle équipe, un nouveau type parmi ceux associés doit être sélectionné.
- Les approvals sont conservés et réévalués selon les nouvelles règles.
- La tâche est placée en première position du backlog de la nouvelle équipe.
- Le projet reste inchangé.
- Les données historiques des anciens sprints ne sont pas modifiées.

## TASK 033 — Implémenter les assignations

**Description**

Permettre plusieurs assignés par tâche.

Tout développeur peut s'assigner une tâche et retirer n'importe quel assigné.

**DoD**
- Une tâche peut avoir plusieurs assignés.
- Tout développeur actif peut s'ajouter comme assigné.
- Tout développeur actif peut retirer n'importe quel assigné.
- Les comptes désactivés restent assignés.
- Les comptes désactivés ne sont pas proposés dans les nouvelles listes d'assignation.
- Les comptes désactivés restent visibles dans les historiques avec leur nom et leur avatar.
- Les assignations ne sont pas supprimées lors de la désactivation d'un compte.

## TASK 034 — Implémenter la suppression des tâches

**Description**

Règles de suppression :
- Une tâche Done ne peut jamais être supprimée.
- Une tâche dans un sprint actif ne peut pas être supprimée.
- Une tâche non Done hors sprint actif peut être supprimée.
- Si elle a participé à un sprint, on archive au lieu de supprimer.
- Si elle n'a jamais participé à un sprint, la suppression est physique.

**DoD**
- Une tâche Done ne peut jamais être supprimée.
- Une tâche dans un sprint actif ne peut pas être supprimée.
- Une tâche ayant participé à un sprint nécessite un commentaire obligatoire de suppression.
- Une tâche archivée reste consultable dans les historiques des sprints.
- Une tâche archivée n'apparaît plus dans les backlogs ni les Kanban.
- Une tâche archivée ne peut pas être restaurée.
- Le commentaire de suppression est conservé dans l'historique de la tâche.
- Une tâche n'ayant jamais participé à un sprint est supprimée physiquement.
- Dans ce dernier cas, commentaires, pièces jointes, approvals et historique de blocage sont également supprimés.
- La suppression physique n'est jamais appliquée à une tâche ayant participé à un sprint.

---

# 6. Backlog et approvals

## TASK 035 — Implémenter le backlog par équipe

**Description**

Afficher les tâches associées à l'équipe sélectionnée sous forme de liste ordonnée.

Le backlog est la représentation persistante de la priorité des tâches.

**DoD**
- Le backlog affiche uniquement les tâches de l'équipe sélectionnée.
- Les tâches sont ordonnées par position.
- Une position plus haute signifie une priorité plus élevée.
- Les tâches Done sont masquées par défaut.
- Les tâches présentes dans un sprint actif sont masquées par défaut.
- Les tâches restent conceptuellement dans le backlog lorsqu'elles entrent dans un sprint.
- L'équipe sélectionnée est conservée lors de la prochaine connexion.
- Les filtres ne modifient pas l'ordre réel des tâches.

## TASK 036 — Implémenter le réordonnancement du backlog

**Description**

Permettre à tout développeur de modifier l'ordre des tâches par drag-and-drop ou mécanisme équivalent.

Ajouter un menu contextuel accessible par clic droit :
- Mettre en haut du backlog.
- Mettre à la fin du backlog.

**DoD**
- Tout développeur peut réordonner les tâches.
- La nouvelle position est persistée.
- Les autres utilisateurs voient le même ordre.
- Une tâche créée arrive en première position.
- Une tâche changeant d'équipe arrive en première position du nouveau backlog.
- Une tâche en sprint actif ne peut pas être réordonnée.
- Le clic droit propose les deux actions demandées.
- Les filtres n'entraînent pas de modification involontaire des positions des tâches masquées.

## TASK 037 — Implémenter le calcul Ready for work

**Description**

Ready for work est un tag automatique, pas un statut ni une colonne.

Une tâche est Ready for work si :
- elle n'est pas bloquée ;
- elle possède au moins le nombre d'approvals requis par son couple type/équipe ;
- les approvals comptabilisés proviennent de développeurs distincts de son créateur.

**DoD**
- Le tag est calculé automatiquement.
- Le créateur ne compte jamais comme approbateur.
- Un approval par développeur est comptabilisé une seule fois.
- Un compte désactivé conserve ses approvals comptabilisés.
- Si le nombre requis est 0, la tâche est automatiquement Ready for work dès sa création, sauf si elle est bloquée.
- Une tâche bloquée n'est jamais Ready for work.
- Le déblocage réévalue automatiquement Ready for work.
- Le tag disparaît automatiquement si les conditions ne sont plus réunies.

## TASK 038 — Implémenter les actions d'approbation

**Description**

Permettre à un développeur d'approuver ou de retirer son approbation d'une tâche.

**DoD**
- Un développeur peut approuver une tâche dont il n'est pas le créateur.
- Le créateur ne peut pas approuver.
- Un développeur peut retirer son propre approval.
- Le nombre d'approvals est actualisé immédiatement.
- Ready for work est recalculé immédiatement.
- Les approbations n'ont aucun lien avec les commentaires.

---

# 7. Kanban et blocages

## TASK 039 — Implémenter le Kanban par équipe et sprint actif

**Description**

Créer un Kanban global filtrable, affichant un seul sprint actif à la fois, correspondant à l'équipe sélectionnée.

Colonnes fixes :
- To do ;
- In progress ;
- Done.

**DoD**
- Le Kanban affiche les tâches du sprint actif de l'équipe sélectionnée.
- Toutes les tâches du sprint sont affichées, y compris Done.
- Les colonnes sont fixes.
- L'ordre des tâches reprend l'ordre du backlog.
- Il n'existe pas de drag-and-drop pour réordonner les tâches dans les colonnes.
- Le changement de statut est distinct du réordonnancement.
- Les filtres sont disponibles sur le Kanban.

## TASK 040 — Implémenter les transitions de statut

**Description**

Permettre de déplacer les tâches entre To do, In progress et Done, en respectant les règles de blocage et d'assignation.

**DoD**
- Une tâche To do peut passer en In progress.
- Une tâche In progress peut passer en To do.
- Une tâche In progress peut passer en Done.
- Une tâche Done d'un sprint actif peut revenir à In progress ou To do.
- Une tâche Done d'un sprint clôturé ne peut plus être réouverte.
- Lorsqu'un développeur passe une tâche To do en In progress sans assigné, il est automatiquement assigné.
- Le changement de statut est refusé si la tâche est bloquée.
- Les transitions sont contrôlées côté backend.

## TASK 041 — Implémenter le blocage des tâches

**Description**

Une tâche ne peut être bloquée que lorsqu'elle est dans un sprint actif et en statut To do ou In progress.

Le blocage exige un commentaire.

**DoD**
- Une tâche Done ne peut pas être bloquée.
- Une tâche To do ou In progress dans un sprint actif peut être bloquée.
- Le commentaire de blocage est obligatoire.
- Le blocage n'est pas une colonne.
- Le blocage remplace visuellement le statut actuel.
- Le blocage empêche tout changement de colonne.
- Une tâche bloquée n'est jamais Ready for work.
- Le commentaire de blocage apparaît dans l'historique de la tâche, pas sur la carte Kanban.
- Tous les événements de blocage sont conservés.

## TASK 042 — Implémenter le déblocage des tâches

**Description**

Seul un assigné peut débloquer une tâche.

Si l'utilisateur n'est pas assigné, afficher un prompt proposant :
- s'assigner ;
- remplacer l'assigné actuel ;
- annuler.

Si plusieurs assignés existent, le remplacement ne concerne que le premier assigné.

**DoD**
- Un assigné peut débloquer une tâche.
- Un utilisateur non assigné ne peut pas la débloquer directement.
- Le prompt propose les trois options.
- L'utilisateur peut s'assigner pour débloquer.
- L'utilisateur peut remplacer le premier assigné pour débloquer.
- Si le seul assigné est désactivé, un autre développeur peut prendre sa place.
- Le remplacement ne supprime pas les autres assignés.
- L'historique du déblocage conserve auteur et horodatage.
- La tâche retrouve automatiquement son statut antérieur au blocage.
- Ready for work est recalculé après déblocage.

## TASK 043 — Appliquer les restrictions des tâches bloquées

**Description**

Tant qu'une tâche est bloquée, seule l'action de déblocage est autorisée parmi les actions de gestion du statut et des assignations.

Les commentaires classiques et pièces jointes via commentaires restent autorisés.

**DoD**
- Le statut ne peut pas être modifié.
- Les assignés ne peuvent pas être modifiés.
- Le déblocage reste possible selon les règles prévues.
- Les commentaires classiques restent autorisés.
- Les pièces jointes ajoutées via un commentaire restent autorisées.
- Le DoD, la description et les autres données de la tâche restent verrouillés selon les règles de sprint.
- Le blocage persiste après clôture du sprint.
- Les restrictions persistent dans le backlog et les sprints suivants jusqu'au déblocage.

---

# 8. Sprints

## TASK 044 — Implémenter la sélection de l'équipe pour les sprints

**Description**

Lors du démarrage d'un sprint, proposer un dropdown avec toutes les équipes actives.

Les équipes dont le développeur est membre sont affichées en tête de liste.

**DoD**
- Toutes les équipes actives sont disponibles.
- Les équipes du développeur sont affichées en premier.
- La sélection n'est pas limitée aux équipes dont il est membre.
- Aucune équipe n'est automatiquement sélectionnée.
- Une équipe archivée n'est pas proposée.
- Une équipe ne peut avoir qu'un seul sprint actif.

## TASK 045 — Implémenter la sélection des tâches d'un sprint

**Description**

Depuis le backlog complet de l'équipe, le développeur clique sur une tâche pour définir une borne de sélection.

Toutes les tâches éligibles précédentes sont sélectionnées jusqu'à la première tâche non Ready for work.

Exemple :
1. Ready
2. Ready
3. Ready
4. Not ready
5. Ready
6. Not ready

Cliquer sur la tâche 6 sélectionne uniquement les tâches 1, 2 et 3.

Note (TASK 121, décision, voir §15) : cet exemple n'est plus appliqué tel quel. La tâche cliquée doit être Ready for work : un clic sur la tâche 4 ou 6 est refusé (aucune sélection, message d'erreur) ; un clic sur la tâche 5 sélectionne les tâches 1, 2 et 3.

Les tâches Done sont exclues automatiquement.

**DoD**
- La sélection se fait sur le backlog complet, sans filtres.
- Le clic sélectionne la tâche choisie et les tâches éligibles précédentes.
- La première tâche non Ready for work arrête la sélection.
- Aucune tâche après cette borne n'est sélectionnée.
- Les tâches Done sont exclues.
- Au moins une tâche doit être sélectionnée pour continuer.
- Le développeur peut réordonner le backlog avant sélection.

## TASK 046 — Implémenter l'étape de préparation du sprint

**Description**

Après sélection, afficher les tâches sélectionnées et permettre de saisir les story points prévisionnels par tâche.

Valeur initiale : story points totaux estimés de la tâche.

La valeur prévisionnelle ne peut pas dépasser le total estimé.

**DoD**
- Chaque tâche sélectionnée est affichée.
- Les story points prévisionnels sont préremplis avec le total estimé.
- Une valeur vide est possible si les règles type/équipe autorisent l'absence de story points.
- Une valeur négative est refusée.
- Les valeurs prévisionnelles ne peuvent pas dépasser le total estimé.
- Le total prévisionnel du sprint est affiché.
- Le développeur peut revenir à la sélection du backlog.
- Les valeurs prévisionnelles déjà saisies sont conservées lors du retour.

## TASK 047 — Implémenter l'historique de capacité des sprints

**Description**

Afficher les story points réalisés lors des quatre derniers sprints clôturés de l'équipe, ainsi que le volume de story points Not planned.

La capacité historique est calculée à partir des tâches planifiées au démarrage du sprint, en excluant celles ajoutées en cours de sprint.

**DoD**
- Jusqu'aux quatre derniers sprints clôturés sont affichés.
- Si moins de quatre sprints existent, seuls ceux disponibles sont affichés.
- Les tâches Not planned sont exclues du calcul de capacité.
- Les story points réalisés des tâches planifiées sont additionnés.
- Le volume Not planned est affiché séparément.
- Aucun historique de capacité n'est affiché s'il n'existe aucun sprint clôturé.

## TASK 048 — Implémenter l'avertissement de capacité

**Description**

Comparer les story points prévisionnels du nouveau sprint à la moyenne des story points réalisés des quatre derniers sprints clôturés.

Afficher un avertissement si l'écart relatif dépasse 10 %.

Formule :

`abs(planned - average) / average`

Si la moyenne est égale à zéro, aucun avertissement n'est affiché.

**DoD**
- La moyenne historique est calculée sur les story points réalisés des tâches planifiées.
- Les tâches Not planned sont exclues.
- L'écart relatif est calculé selon la formule spécifiée.
- L'avertissement apparaît uniquement si l'écart est strictement supérieur à 10 %.
- La moyenne nulle désactive l'avertissement.
- L'utilisateur doit confirmer pour continuer malgré l'avertissement.

## TASK 049 — Implémenter les validations avant démarrage

**Description**

Avant de démarrer, vérifier les règles type/équipe de toutes les tâches sélectionnées.

Si des tâches sans story points sont présentes alors que les règles autorisent cette situation, afficher un avertissement et demander confirmation.

Si les story points sont obligatoires, une tâche sans valeur doit être exclue du démarrage.

**DoD**
- Une tâche non Ready for work ne peut pas être démarrée dans un sprint.
- Les règles de story points obligatoires sont vérifiées.
- Une tâche sans story points mais autorisée par les règles peut être ajoutée.
- L'utilisateur est averti des tâches sans story points.
- Une confirmation est nécessaire pour continuer.
- Les tâches non autorisées ne peuvent pas être ajoutées malgré une confirmation.
- Les règles sont revérifiées au moment réel du démarrage.

## TASK 050 — Implémenter le démarrage du sprint

**Description**

Créer et démarrer le sprint manuellement.

Le nom est automatiquement généré sous la forme `Sprint X - Nom de l'équipe`.

X est le numéro suivant dans la séquence de sprints de l'équipe.

**DoD**
- Le démarrage est manuel.
- La date de début correspond exactement à l'heure de lancement.
- Le nom est généré automatiquement.
- Le numéro de sprint est incrémenté par équipe.
- Le nom n'est pas modifiable.
- Une équipe ne peut avoir qu'un sprint actif.
- Les tâches sélectionnées deviennent des occurrences du sprint.
- Le statut courant des tâches est conservé lors de l'entrée dans un sprint si elles ont déjà participé à un sprint.
- Les tâches n'ayant jamais participé à un sprint entrent en To do.
- Les données de planification initiale sont conservées dans les occurrences.

## TASK 051 — Implémenter l'ajout de tâches à un sprint actif

**Description**

Permettre d'ajouter une tâche Ready for work à un sprint déjà actif.

La tâche doit respecter les règles absolues du couple type/équipe, notamment approvals et story points obligatoires.

Les tâches ajoutées après le démarrage sont marquées Not planned.

**DoD**
- Une tâche peut être ajoutée en cours de sprint uniquement si elle est Ready for work.
- Les règles type/équipe sont vérifiées au moment de l'ajout.
- Les story points sont obligatoires si la règle l'exige.
- Une tâche ajoutée en cours de sprint est marquée Not planned dans l'historique.
- Son statut courant est conservé si elle a déjà participé à un sprint.
- Une tâche n'ayant jamais participé à un sprint entre en To do.
- L'occurrence du sprint conserve l'indication Not planned.
- Une tâche bloquée ne peut pas être ajoutée.
- Le backlog reste conceptuellement intact.

## TASK 052 — Implémenter la clôture du sprint : préparation

**Description**

Au premier clic sur Terminer sprint, afficher une page de clôture listant uniquement les tâches du sprint.

Pour chaque tâche afficher :
- titre ;
- assignés ;
- statut actuel ;
- story points prévus ;
- total story points initial.

Permettre de renseigner :
- story points réalisés ;
- story points restants révisés.

**DoD**
- La page n'affiche que les tâches du sprint.
- Les valeurs initiales sont visibles.
- Les story points réalisés sont obligatoires pour toutes les tâches.
- La valeur 0 est autorisée pour les story points réalisés.
- Les story points réalisés peuvent dépasser le total initial.
- Les story points restants révisés sont obligatoires si la tâche n'est pas Done.
- Les story points restants doivent être strictement supérieurs à 0 si la tâche n'est pas Done.
- Les story points restants doivent être égaux à 0 si la tâche est Done.
- Les story points restants peuvent dépasser le total initial.
- Le total révisé est calculé comme la somme des story points réalisés et restants.
- Les tâches sans story points initiaux suivent les mêmes règles de saisie des valeurs réalisées et restantes.

## TASK 053 — Implémenter les commentaires de modification des story points

**Description**

Toute modification des story points lors de la clôture doit être accompagnée d'un commentaire obligatoire.

Les valeurs initiales doivent être conservées pour comparaison avec les valeurs révisées.

**DoD**
- Toute modification de story points à la clôture exige un commentaire.
- Le commentaire est associé à la tâche et à son occurrence de sprint.
- Les valeurs initiales ne sont jamais écrasées.
- Les valeurs révisées sont conservées séparément.
- Les story points réalisés sont stockés.
- Les story points restants révisés sont stockés.
- Le total révisé est calculé.
- Le commentaire est consultable dans l'historique de la tâche et du sprint.

## TASK 054 — Implémenter la clôture définitive du sprint

**Description**

Après validation de la page de clôture, un second clic sur Terminer sprint clôture définitivement le sprint.

**DoD**
- La date de fin correspond exactement à l'heure de clôture.
- Le sprint ne peut plus être réouvert.
- Les occurrences de tâches conservent leurs données de clôture.
- Les tâches restent conceptuellement dans le backlog.
- Les tâches conservent leur statut courant.
- Les tâches Done ne peuvent plus être réouvertes.
- Les tâches non Done peuvent être sélectionnées dans un sprint ultérieur.
- Les tâches bloquées restent bloquées.
- Les tâches Done sont exclues des prochains sprints.
- Les données historiques sont immuables.

## TASK 055 — Implémenter la consultation des sprints clôturés

**Description**

Permettre de consulter à tout moment les sprints clôturés et leurs tâches.

**DoD**
- Un sprint clôturé peut être consulté.
- Ses tâches sont affichées.
- Les données propres à chaque occurrence sont affichées.
- Les commentaires et données de clôture sont consultables.
- Les tâches archivées restent consultables dans les historiques.
- Aucune action ne permet de rouvrir le sprint.

## TASK 056 — Implémenter l'historique des tâches

**Description**

Permettre de consulter la liste des sprints auxquels une tâche a participé et les détails de chaque participation.

**DoD**
- Une tâche expose la liste de ses sprints.
- Chaque sprint conserve statut initial et statut final.
- Chaque sprint conserve les story points initiaux et révisés.
- Chaque sprint conserve les commentaires pertinents.
- Les événements de blocage et déblocage restent consultables.
- Les informations d'un sprint ne sont pas modifiées par les changements ultérieurs de la tâche.
- Une tâche archivée conserve cet historique.

---

# 9. Filtres et affichage réunion manager

## TASK 057 — Implémenter les filtres combinables

**Description**

Ajouter des filtres combinables sur :
- projet ;
- type ;
- assigné ;
- équipe ;
- statut.

Chaque filtre peut accepter plusieurs valeurs.

Chaque vue conserve ses propres filtres.

**DoD**
- Les filtres peuvent être combinés.
- Plusieurs valeurs peuvent être sélectionnées pour un même filtre.
- Les filtres sont disponibles sur le backlog.
- Les filtres sont disponibles sur le Kanban.
- Les filtres sont disponibles sur les sprints clôturés.
- Chaque vue conserve son propre état de filtre.
- Les filtres d'une vue n'affectent pas les autres vues.
- Les filtres ne modifient pas les données sous-jacentes ni l'ordre réel du backlog.

## TASK 058 — Implémenter l'affichage HTML de réunion manager

**Description**

Créer une vue HTML destinée à présenter un sprint lors d'une réunion manager.

Ce n'est pas un export PDF ou un document optimisé pour l'impression.

Le rendu doit refléter le sprint et les filtres actuellement sélectionnés.

Colonnes et informations :
- projet ;
- titre ;
- type ;
- assignés ;
- statut au début du sprint ;
- statut à la fin du sprint ;
- statut attendu ;
- commentaires pertinents ;
- story points prévus et totaux initiaux ;
- story points réalisés ;
- story points restants et total révisés.

**DoD**
- La vue représente le sprint sélectionné.
- Les filtres actifs sont appliqués.
- Les colonnes demandées sont affichées.
- Le statut initial des tâches ajoutées en cours de sprint est Not planned.
- Le statut attendu est calculé au début du sprint :
  - In progress si les story points prévus sont inférieurs au total estimé ;
  - In progress si ni prévision ni total ne sont renseignés (TASK 141, décision à valider, voir §15) ;
  - Done sinon.
- Le statut attendu des tâches ajoutées en cours de sprint est Not planned.
- Blocked n'est jamais un statut attendu.
- Un blocage ne modifie pas le statut attendu.
- Les commentaires de blocage pertinents sont visibles.
- Les commentaires de modification des story points à la clôture sont visibles.
- Les commentaires de suppression sont visibles si applicables.
- Les story points initiaux et révisés sont distingués.
- Le DoD n'est pas affiché.
- Le rendu est lisible dans un navigateur desktop.
- Aucun export PDF ou optimisation d'impression n'est requis.

---

# 10. Serveur MCP pour agents IA

## TASK 059 — Concevoir et implémenter le serveur MCP

**Description**

Créer un serveur MCP permettant à des agents IA d'interagir avec l'application.

L'agent agit toujours au nom d'un développeur identifié par son jeton MCP personnel.

Le serveur MCP doit exposer uniquement les opérations nécessaires à la prise en charge autonome des tâches.

**DoD**
- Le serveur MCP est déployable sur le réseau interne.
- Les outils sont documentés.
- Chaque requête authentifiée est associée à un développeur.
- Les règles métier du backend sont réutilisées.
- Le MCP ne contourne aucune validation métier.
- Un jeton invalide ou révoqué est refusé.
- Un compte désactivé ne peut plus utiliser le MCP.

## TASK 060 — Implémenter l'authentification MCP

**Description**

Authentifier chaque agent avec le jeton personnel du développeur.

Le jeton est généré automatiquement à la création du compte, reste visible dans les paramètres et n'est pas révocable par le développeur dans l'interface.

La désactivation du compte invalide le jeton.

**DoD**
- Le jeton est généré à la création du compte.
- Le jeton est visible dans les paramètres du développeur.
- Le jeton est transmis à chaque requête MCP.
- Le serveur identifie le développeur associé.
- Un jeton inconnu est refusé.
- Un jeton associé à un compte désactivé est refusé.
- La désactivation invalide immédiatement les accès MCP.
- Le MCP ne permet pas de changer l'identité du développeur transmis.

## TASK 061 — Implémenter l'endpoint de préparation à la création

**Description**

Exposer un endpoint retournant les données nécessaires à la création d'une tâche.

Il doit renvoyer :
- tous les projets actifs ;
- toutes les équipes auxquelles appartient le développeur authentifié ;
- pour chaque équipe, les types associés.

Les règles détaillées type/équipe ne sont pas nécessaires dans cette réponse.

**DoD**
- Un seul endpoint retourne toutes les informations.
- Les projets actifs sont retournés avec leurs IDs et noms.
- Les équipes du développeur sont retournées avec leurs IDs et noms.
- Chaque équipe contient la liste de ses types associés.
- Les types possèdent des IDs et noms.
- Les équipes dont le développeur n'est pas membre ne sont pas retournées.
- Les projets ne sont pas filtrés par équipe.
- Les données sont suffisantes pour préparer une création de tâche sans autre requête de catalogue.

## TASK 062 — Implémenter la récupération d'une tâche par ID

**Description**

Permettre à un agent de récupérer une tâche à partir de son ID.

La réponse contient toutes les données de la tâche et les informations complètes du projet associé.

**DoD**
- La tâche est récupérable par ID.
- Le serveur vérifie que la tâche existe.
- Toutes les données de la tâche sont retournées.
- Le projet associé est retourné avec ses informations.
- Les commentaires sont inclus.
- L'historique des blocages est inclus.
- Les assignés et approvals sont inclus.
- Les pièces jointes et références de contenu riche sont accessibles.
- Le DoD est inclus.
- La récupération n'est pas limitée aux équipes du développeur.
- Une tâche supprimée physiquement ou inconnue ne peut pas être retournée.
- Les tâches archivées ne font pas partie du périmètre opérationnel MCP.

## TASK 063 — Implémenter la liste des tâches disponibles pour les agents

**Description**

Permettre à un agent de récupérer les tâches :
- To do ;
- non assignées ;
- non bloquées ;
- appartenant aux sprints actifs des équipes auxquelles appartient le développeur authentifié.

**DoD**
- Seules les tâches To do sont retournées.
- Seules les tâches non assignées sont retournées.
- Les tâches bloquées sont exclues.
- Seules les tâches de sprints actifs sont retournées.
- Seules les équipes du développeur sont prises en compte.
- Les tâches du backlog hors sprint actif ne sont pas retournées.
- Les tâches d'autres équipes ne sont pas retournées.
- Les données retournées contiennent au minimum les IDs et informations nécessaires pour choisir une tâche.
- La liste ne modifie aucune assignation ni aucun statut.

## TASK 064 — Implémenter la création de tâches via MCP

**Description**

Permettre à un agent de créer une tâche dans le backlog.

Champs acceptés :
- titre ;
- description ;
- DoD ;
- ID du projet ;
- ID de l'équipe ;
- ID du type.

Ne pas accepter :
- story points ;
- assignés.

Le DoD est obligatoire et doit contenir un contenu libre non vide.

**DoD**
- La tâche est créée uniquement dans le backlog.
- Le titre est obligatoire.
- Le projet est obligatoire et doit exister.
- L'équipe est obligatoire et doit être une équipe du développeur authentifié.
- Le type est obligatoire et doit être associé à l'équipe sélectionnée.
- Le serveur vérifie la cohérence des trois IDs.
- Le DoD est obligatoire et non vide.
- La description est facultative.
- Les story points ne peuvent pas être fournis par le MCP.
- Les assignés ne peuvent pas être fournis par le MCP.
- Le créateur de la tâche est le développeur associé au jeton.
- La tâche reçoit le statut To do.
- La tâche est placée en première position du backlog de l'équipe.
- Les règles d'approvals du couple type/équipe s'appliquent.
- Les capacités de contenu riche sont identiques à celles de l'interface.
- Images et fichiers peuvent être ajoutés avec les mêmes capacités techniques que l'interface.
- Aucune confirmation d'anonymisation n'est demandée au MCP.
- La tâche créée est retournée avec son ID.

## TASK 065 — Implémenter le passage en In progress via MCP

**Description**

Permettre à un agent de passer une tâche en In progress lorsqu'elle est prise en charge par le développeur associé au jeton.

L'assignation est implicite.

**DoD**
- L'agent peut passer une tâche To do en In progress.
- La tâche doit être assignée à personne ou déjà assignée au développeur identifié.
- Si elle n'est pas assignée, le développeur identifié est automatiquement ajouté comme assigné.
- L'agent ne peut pas passer en In progress une tâche assignée exclusivement à un autre développeur.
- Une tâche bloquée ne peut pas être déplacée.
- Les règles de transition de statut sont identiques à celles de l'interface.
- L'opération est validée côté backend.
- Le résultat retourne le statut et les assignés actualisés.

## TASK 066 — Implémenter le passage en Done via MCP

**Description**

Permettre à l'agent de passer en Done une tâche déjà assignée au développeur identifié par son jeton.

**DoD**
- L'agent peut passer une tâche In progress en Done.
- La tâche doit être assignée au développeur identifié.
- Une tâche bloquée ne peut pas être déplacée.
- Une tâche déjà clôturée et définitive ne peut pas être réouverte ou modifiée.
- Les règles de transition sont identiques à celles de l'interface.
- Le statut est mis à jour côté backend.
- Le résultat retourne le statut actualisé.

## TASK 067 — Implémenter les commentaires MCP

**Description**

Permettre à un agent d'ajouter un commentaire à une tâche accessible.

Aucune restriction d'assignation n'est appliquée pour les commentaires.

**DoD**
- Un agent peut commenter une tâche existante accessible par ID.
- L'ajout de commentaire n'exige pas que la tâche soit assignée au développeur identifié.
- Le commentaire est attribué au développeur identifié par le jeton.
- Le commentaire accepte les mêmes capacités de contenu riche que l'interface.
- Les images et fichiers sont pris en charge.
- L'ajout ne modifie pas les approvals.
- Le commentaire est conservé dans l'historique de la tâche.

## TASK 068 — Interdire les opérations MCP non autorisées

**Description**

Le MCP ne doit pas exposer d'opérations de modification générale des tâches.

Il ne doit pas permettre :
- la modification du titre ;
- la modification de la description ;
- la modification du DoD ;
- la modification des story points ;
- la modification du projet, de l'équipe ou du type ;
- la modification directe des assignés ;
- l'approbation ;
- le déblocage ;
- la suppression ;
- la clôture d'un sprint.

**DoD**
- Aucun outil MCP ne permet ces opérations.
- Les outils disponibles sont limités aux fonctionnalités définies.
- Les contrôles sont effectués côté serveur.
- Un agent ne peut pas contourner ces restrictions en appelant directement une API interne.
- Le MCP ne permet pas de modifier l'identité associée au jeton.

---

# 11. Interface utilisateur et navigation

## TASK 069 — Implémenter la navigation principale

**Description**

Créer une interface desktop permettant d'accéder aux principales sections :
- backlog ;
- Kanban ;
- sprints clôturés ;
- gestion des équipes ;
- gestion des projets ;
- gestion des types ;
- paramètres du compte.

**DoD**
- Toutes les sections sont accessibles depuis la navigation.
- L'équipe sélectionnée est visible.
- Le changement d'équipe est possible.
- L'équipe sélectionnée est conservée entre les connexions.
- L'interface est conçue pour desktop.
- Les sections sont accessibles selon les règles métier définies.

## TASK 070 — Implémenter le détail d'une tâche

**Description**

Créer une page ou un panneau de détail affichant l'ensemble des informations d'une tâche.

**DoD**
- Le titre est affiché.
- La description riche est affichée.
- Le DoD riche est affiché.
- Le projet, l'équipe et le type sont affichés.
- Les story points sont affichés.
- Les assignés sont affichés.
- Les approvals sont affichés.
- Le tag Ready for work est affiché si applicable.
- Le tag Blocked est affiché si applicable.
- Les commentaires sont affichés.
- Les pièces jointes sont accessibles.
- L'historique de blocage est consultable.
- L'historique des sprints est consultable.
- Les actions disponibles respectent le statut et les règles de modification.

## TASK 071 — Implémenter les menus contextuels et confirmations

**Description**

Ajouter les menus et prompts nécessaires aux opérations sensibles :
- suppression ;
- archivage ;
- réaffectation ;
- blocage ;
- déblocage ;
- démarrage et clôture de sprint ;
- confirmation d'anonymisation ;
- avertissement de capacité ;
- confirmation de story points manquants.

**DoD**
- Les opérations sensibles demandent les confirmations prévues.
- Les confirmations affichent clairement les conséquences.
- Les actions annulées ne modifient aucune donnée.
- Les opérations sont validées côté backend même si le frontend les masque.
- Les messages d'erreur sont explicites.

---

# 12. Recherche, cohérence et qualité

## TASK 072 — Implémenter les validations métier centralisées

**Description**

Centraliser les règles métier dans les services backend afin qu'elles soient identiques entre l'interface et le MCP.

**DoD**
- Les règles d'approvals sont centralisées.
- Les règles de story points sont centralisées.
- Les transitions de statut sont centralisées.
- Les règles de blocage sont centralisées.
- Les règles de suppression et d'archivage sont centralisées.
- Les règles de sprint sont centralisées.
- Les règles de modification pendant un sprint sont centralisées.
- Le MCP et l'interface utilisent les mêmes services métier.
- Les validations ne dépendent pas uniquement du frontend.

## TASK 073 — Implémenter les tests unitaires métier

**Description**

Créer des tests unitaires couvrant les règles métier critiques.

**DoD**
- Les tests couvrent Ready for work.
- Les tests couvrent les approbations du créateur.
- Les tests couvrent les comptes désactivés.
- Les tests couvrent les règles type/équipe.
- Les tests couvrent les transitions de statut.
- Les tests couvrent les blocages et déblocages.
- Les tests couvrent la sélection des tâches de sprint.
- Les tests couvrent les story points.
- Les tests couvrent les suppressions et archivages.
- Les tests couvrent les restrictions MCP.

## TASK 074 — Implémenter les tests d'intégration API et MCP

**Description**

Créer des tests d'intégration couvrant les parcours complets depuis l'interface et le MCP.

**DoD**
- Un développeur peut être invité et créer son compte.
- Un développeur peut créer une tâche.
- Une tâche peut recevoir des approvals.
- Une tâche peut entrer dans un sprint.
- Une tâche peut être bloquée et débloquée.
- Un sprint peut être clôturé.
- Une tâche peut participer à plusieurs sprints.
- Un agent peut récupérer une tâche disponible.
- Un agent peut passer une tâche en In progress et être automatiquement assigné.
- Un agent peut passer sa tâche en Done.
- Un agent peut créer une tâche avec DoD obligatoire.
- Les restrictions d'accès MCP sont testées.

## TASK 075 — Implémenter la gestion des erreurs et des conflits concurrents

**Description**

Protéger les opérations métier contre les appels simultanés et les changements d'état concurrents.

Exemples :
- deux développeurs déplacent la même tâche ;
- deux agents tentent de prendre la même tâche ;
- deux utilisateurs démarrent simultanément un sprint pour la même équipe ;
- une règle type/équipe change pendant une opération de planification.

**DoD**
- Les transitions concurrentes ne produisent pas de données incohérentes.
- Une tâche ne peut pas être prise simultanément par deux développeurs sans que le second appel soit rejeté ou traité selon l'état réel.
- Une équipe ne peut pas avoir deux sprints actifs.
- Les règles métier sont revérifiées au moment de l'écriture.
- Les erreurs de conflit sont retournées de manière explicite.
- Les opérations critiques utilisent des transactions ou un mécanisme équivalent.

## TASK 076 — Implémenter les sauvegardes et la conservation des données

**Description**

Prévoir une stratégie de sauvegarde de la base de données et des fichiers joints.

Les données historiques et les tâches archivées doivent pouvoir être restaurées après incident.

**DoD**
- Une procédure de sauvegarde est documentée.
- Les fichiers joints sont inclus.
- La base de données et les fichiers sont sauvegardés de manière cohérente.
- Une procédure de restauration est documentée.
- Un test de restauration est réalisé.
- Les données historiques sont conservées conformément aux règles d'archivage.

## TASK 077 — Documenter les API et le MCP

**Description**

Fournir une documentation exploitable par les développeurs et les agents IA.

**DoD**
- Les endpoints API sont documentés.
- Les modèles de données principaux sont documentés.
- Les outils MCP sont documentés.
- Les paramètres et réponses sont documentés.
- Les erreurs possibles sont documentées.
- Les règles d'authentification MCP sont documentées.
- Un exemple de configuration d'un agent MCP est fourni.
- Les conventions d'ID et de contenu riche sont documentées.

---

# 13. Dépendances et organisation recommandée des agents

## Ordre de réalisation

### Phase A — Socle

Tâches : 001 à 011.

Ces tâches établissent les modèles et l'architecture. Elles doivent être terminées avant les implémentations fonctionnelles dépendantes.

### Phase B — Comptes et référentiels

Tâches : 012 à 025.

Dépendances principales :
- 012 dépend de 001 et 002.
- 013 à 017 dépendent de 002 et 012.
- 018 à 025 dépendent des modèles correspondants.
- 023 à 025 nécessitent les modèles type/équipe et tâche.

### Phase C — Tâches et backlog

Tâches : 026 à 038.

Dépendances principales :
- 026 à 034 dépendent des modèles de tâches et des référentiels.
- 031 dépend du modèle approvals.
- 037 et 038 dépendent des règles type/équipe et approvals.
- 035 et 036 dépendent du modèle de position du backlog.

### Phase D — Kanban et blocages

Tâches : 039 à 043.

Dépendances principales :
- 039 et 040 dépendent des modèles sprint et tâche.
- 041 à 043 dépendent du modèle blocage et des transitions de statut.

### Phase E — Sprints

Tâches : 044 à 056.

Dépendances principales :
- 045 à 051 dépendent du backlog, Ready for work et des règles type/équipe.
- 052 à 054 dépendent du modèle d'occurrence de sprint et des story points.
- 055 et 056 dépendent des historiques d'occurrences.

### Phase F — Filtres et affichage

Tâches : 057 et 058.

Dépendent des vues backlog, Kanban et sprint.

### Phase G — MCP

Tâches : 059 à 068.

Dépendent des modèles et services métier des phases précédentes. Le MCP doit appeler les mêmes services métier que l'interface.

### Phase H — Interface et qualité

Tâches : 069 à 077.

La navigation et les écrans peuvent être réalisés en parallèle avec les services métier, à condition que les contrats API soient définis.

## Limites de responsabilité entre agents

Pour limiter les conflits de code :

- **Agent socle** : migrations, schéma de données, configuration et architecture.
- **Agent authentification** : comptes, sessions, invitations et jetons.
- **Agent référentiels** : équipes, projets, types et règles type/équipe.
- **Agent tâches** : création, édition, commentaires, pièces jointes et approvals.
- **Agent backlog/Kanban** : ordre, vues, statuts et blocages.
- **Agent sprints** : sélection, démarrage, clôture et historique.
- **Agent MCP** : serveur MCP et outils, sans accès direct aux tables hors services applicatifs.
- **Agent frontend** : navigation, composants et pages.
- **Agent qualité** : tests unitaires, intégration et validation des parcours.

Les agents doivent partager des contrats de services et de données stables. Aucun agent ne doit créer une seconde implémentation d'une règle métier déjà centralisée.

---

# 14. Règles transverses à respecter

1. Toute tâche est associée à un seul projet, une seule équipe et un seul type.
2. Les projets sont indépendants des équipes.
3. Les sprints appartiennent à une seule équipe et peuvent contenir plusieurs projets.
4. Les types sont globaux et peuvent être partagés entre équipes.
5. Les règles d'approvals et de story points sont propres à chaque couple type/équipe.
6. Ready for work est un tag calculé, jamais un statut.
7. Blocked est un état temporaire, jamais une colonne.
8. Une tâche bloquée ne peut pas changer de statut ni d'assignés.
9. Le blocage empêche Ready for work et persiste jusqu'au déblocage.
10. Le déblocage restaure le statut antérieur au blocage.
11. Une tâche dans un sprint actif est verrouillée, sauf les exceptions définies.
12. Les tâches Done d'un sprint clôturé sont définitives.
13. Une tâche peut participer à plusieurs sprints successifs.
14. Les données propres à chaque occurrence de sprint sont conservées.
15. Les tâches ajoutées après démarrage sont Not planned.
16. Les tâches archivées restent visibles dans les historiques mais jamais dans les backlogs ou Kanban.
17. Les commentaires n'affectent jamais les approvals.
18. L'ajout direct d'une pièce jointe n'affecte pas les approvals, mais sa suppression ou son remplacement les réinitialise si la tâche est Ready for work dans le backlog.
19. Les changements de projet, équipe et type conservent les approvals.
20. Toute modification du contenu d'une tâche Ready for work dans le backlog réinitialise les approvals, sauf exceptions explicites.
21. Le DoD est facultatif dans l'interface, obligatoire et non vide pour une création MCP.
22. Le DoD suit les mêmes restrictions de modification que la description.
23. Les agents MCP agissent au nom d'un développeur authentifié par son jeton personnel.
24. Le MCP ne doit exposer que les opérations explicitement définies.
25. Le MCP et l'interface doivent partager les mêmes règles métier.

---

# 15. Points à signaler à l'implémentation

Les éléments ci-dessous ne doivent pas être interprétés comme de nouvelles décisions métier. Ils servent à éviter des choix techniques arbitraires :

- Le format exact de stockage du contenu riche (description, DoD, commentaires) doit être choisi et documenté avant le développement des éditeurs et du MCP.
- La politique de stockage des fichiers, les sauvegardes et les limites serveur doivent être définies dans la configuration de déploiement.
- Le format exact des story points doit permettre les nombres positifs ou nuls et les valeurs décimales, sans imposer de pas fixe.
- Les dates des événements doivent être conservées avec leur fuseau ou sous forme UTC avec conversion d'affichage.
- Les opérations de démarrage et clôture de sprint, de changement de statut et d'assignation doivent être atomiques.
- Le jeton MCP doit être stocké de manière sécurisée. Son affichage permanent dans les paramètres implique de définir une stratégie de stockage permettant sa restitution, sans le journaliser.
- La confirmation d'anonymisation est une règle d'interface humaine ; elle ne doit pas être ajoutée artificiellement aux appels MCP.
- Le serveur MCP doit exposer des outils suffisamment descriptifs pour permettre aux agents de comprendre les erreurs et les règles de transition.
- Transitions de statut hors sprint actif (TASK 119, règle par défaut, décision produit à valider) : un changement de statut n'est autorisé que pour une tâche prenant part à un sprint actif. Hors sprint actif (backlog, ou sprints clos uniquement), la tâche ne peut pas être démarrée ni terminée, ni repasser de In progress à To do : l'API répond 409 `status_transition_outside_active_sprint` et les outils MCP `start_task` et `finish_task` refusent de la même façon. Une tâche Done hors sprint actif garde son refus de réouverture existant.
- Borne de sélection d'un sprint non Ready for work (TASK 121, décision) : la tâche cliquée pour définir la borne doit être Ready for work, puisque le clic la sélectionne (DoD 045) et qu'elle ne peut pas être écartée silencieusement. Une borne non Ready for work (bloquée comprise) est refusée : `POST /api/teams/{id}/sprint-selection` répond 422 `{"error"}` (`SprintSelectionBound`) et l'interface affiche le message sans rien sélectionner. Cela remplace l'exemple de la TASK 045 (clic sur la tâche 6 non Ready → tâches 1, 2 et 3) : avec R R R N R N, un clic sur la tâche 4 ou 6 est refusé, un clic sur la tâche 5 sélectionne 1, 2 et 3. Tests : SprintSelectionBoundTest, SprintSelectionNotReadyBoundApiTest.
- Actions de gestion des équipes (TASK 127, décision, contredit la DoD 018 annotée) : la suppression est refusée si l'équipe a déjà eu un sprint ou si des tâches (archivées comprises) lui sont rattachées ; l'archivage est possible pour une équipe ayant eu un sprint ou ayant des tâches (une équipe sans sprint ni tâche se supprime). Une équipe sans sprint mais avec tâches est donc archivable mais non supprimable : `GET /api/teams/management` renvoie `archive` à true et `delete` à false.
- Statut attendu d'une tâche planifiée au démarrage du sprint (TASK 141, règle par défaut, décision produit à valider) : prévision et total présents, In progress si prévu < total, Done sinon ; ni prévision ni total, In progress ; prévision absente avec un total connu, Done ; prévision 0 sans total, Done. Le statut attendu d'une tâche planifiée n'est jamais Not planned (réservé aux tâches ajoutées en cours de sprint). Les occurrences existantes gardent leur statut calculé.
- Persistance des filtres (TASK 139, règle par défaut, décision produit à valider) : l'état des filtres de chaque vue (backlog, Kanban, sprints clos) est conservé en mémoire pendant la session de navigation et restauré au rechargement de la page via `sessionStorage`, un état par vue, les vues restant indépendantes. `localStorage` n'est jamais utilisé pour cet état ; un nouvel onglet démarre sans filtre ; un stockage indisponible ou illisible laisse le comportement en mémoire seule. Les filtres ne modifient ni les données ni l'ordre du backlog.
- Équipes archivées consultables (TASK 150, règle par défaut, décision produit à valider) : (1) le sélecteur d'équipe de l'en-tête charge toutes les équipes (`GET /api/teams?includeArchived=true`), affiche les équipes actives puis, s'il y en a, un groupe « Équipes archivées » ; une équipe archivée sélectionnée est signalée dans l'en-tête (« archivée, consultation ») et n'est plus écartée au chargement de la session. (2) Pour une équipe archivée sélectionnée, le backlog, le Kanban et les sprints clôturés restent accessibles et les tâches modifiables, mais « Nouvelle tâche » et « Démarrer un sprint » ne sont pas proposés (le backend les refuse déjà). (3) `PUT /api/me/selected-team` accepte une équipe archivée (204) et `GET /api/me/preferences` renvoie la préférence telle que stockée. (4) L'historique d'une tâche renvoie, pour chaque sprint clôturé, vers la consultation du sprint (`/sprints/:id/meeting`), ce qui donne accès aux sprints d'une équipe archivée sans la sélectionner ; pas de lien pour un sprint en cours. Sort de la TASK 126 : l'archivage d'une équipe continue de la désélectionner pour les développeurs qui l'avaient sélectionnée (la réactivation ne restaure rien), mais cette règle ne s'applique plus qu'à ce seul moment : une équipe archivée peut ensuite être choisie explicitement en consultation.


- Règles métier du sprint côté frontend (TASK 175, décision) : le frontend n'a plus de copie de `PlannedStoryPoints`, `SprintSelectionBound`, `SprintClosingRule` ni de la règle d'archivage. La sélection est demandée au serveur à chaque clic (`POST sprint-selection`) ; un refus est affiché avec le titre de la tâche cliquée suivi du message du serveur. La préparation affiche les violations et le total de la dernière réponse `sprint-preparation` (« Continuer » désactivé tant qu'une vérification est en cours). La page de clôture fait vérifier chaque modification par `closing-validation` (violations, total révisé, champ commentaire quand le serveur indique une modification) ; « Vérifier le sprint » reste l'étape qui propose la clôture définitive (remplacé depuis : voir la décision « bouton Vérifier le sprint supprimé »). Le détail d'une tâche expose `actions.delete` = `"archive"` | `"delete"` | `false` (issu de `TaskDeletionRule`).
- Comparaison des story points et tâches sans story points initiaux (TASK 178, règle par défaut, décision produit à valider) : les story points sont comparés avec une tolérance (`StoryPoints::equals()`, écart < 1e-9) et non à l'identité, de sorte que 0,1 réalisé + 0,2 restant pour un total initial de 0,3 n'est pas une modification. Une tâche sans story points initiaux (total initial vide, compté 0) dont la clôture saisit un total révisé non nul est une modification : un commentaire est exigé. Un total révisé nul n'est pas une modification.
- Confirmation exigée par le backend (TASK 155, décision, choix par défaut) : la phrase « validées côté backend » de la DoD 071 vise aussi la confirmation elle-même pour les opérations irréversibles. `DELETE /api/teams/{id}` et `DELETE /api/task-types/{id}` (suppression simple ou avec `replacementTaskTypeId`) exigent `{"confirmed": true}` (booléen strict) ; sans lui, 422 `{"error"}`, vérifié après les refus métier (409, 422 de remplaçant) et avant toute écriture, comme pour la suppression de tâche (TASK 107). Les opérations réversibles — archivage d'équipe, blocage, déblocage — n'exigent pas le drapeau : leur confirmation reste côté interface (`ConfirmedAction`, avec les conséquences affichées). La dissociation d'un type d'une équipe reste hors périmètre.

- Rapport de réunion pour le sprint actif et données figées (TASK 156, règle par défaut, décision produit à valider) : (1) le rapport de réunion (`GET /api/sprints/{id}/meeting-report`, `/sprints/:id/meeting`) est disponible pour le sprint actif, avec un lien « Vue réunion » dans le Kanban qui transmet les filtres actifs. Pour un sprint actif, la date de fin, le statut de fin, les story points réalisés, restants et le total révisé valent « - » (null), il n'y a pas de commentaire de clôture, et projet, titre, assignés et filtres (projet, assigné, statut) portent sur les valeurs courantes de la tâche. `GET /api/sprints/{id}` reste réservé aux sprints clos (409 pour un sprint actif). (2) À la clôture du sprint, le projet, le titre et les assignés (dans l'ordre) de chaque tâche sont figés sur son occurrence (`SprintOccurrence::recordClosing()`) ; le rapport d'un sprint clos les affiche, et les filtres projet et assigné d'un sprint clos portent sur ces valeurs figées (donc aussi pour `GET /api/sprints/{id}`) : renommer, déplacer de projet ou réassigner une tâche après la clôture ne change plus le rapport. La migration remplit les occurrences des sprints déjà clos à partir de l'état courant des tâches au moment de la migration, faute d'historique. Un projet figé par un sprint clos ne peut plus être supprimé physiquement (archivage possible).

- TASK 148 — Changement de projet depuis l'édition d'une tâche : seul un projet actif existant peut être choisi (PATCH /api/tasks/{id} n'accepte que projectId, pas de projectName) ; pour un nouveau projet, le créer d'abord depuis l'écran Projets.

- Sens du filtre « équipe » (TASK 157, décision, option (b) par défaut) : sur les sprints clôturés et le rapport de réunion, le filtre `team` porte sur l'équipe actuelle de la tâche (`Task::getTeam()`) et non plus sur l'équipe du sprint (remplace la règle de la TASK 124) ; une tâche déplacée après le sprint est retrouvée sous sa nouvelle équipe. Sur le backlog et le Kanban, déjà limités à une équipe, le filtre est masqué dans l'interface (l'API accepte toujours `team`, redondant) : cela contredit la DoD de la TASK 057 qui citait l'équipe parmi les filtres, consigné ici. Sur les sprints clôturés, les choix sont toutes les équipes, archivées comprises (plus simple et plus stable que de les dériver des tâches d'un sprint ouvert : la barre est affichée avant l'ouverture d'un sprint et ses valeurs sont reportées sur la vue de réunion).
- Filtre type des sprints clôturés et du rapport de réunion (TASK 168, règle par défaut, décision produit à valider) : sur les sprints clôturés et sur le rapport de réunion (sprint clos ou actif), le filtre « type » porte sur le type d'entrée de la participation (`typeAtEntry`, celui affiché dans la ligne) et non sur le type courant de la tâche. La vue d'un sprint clôturé affiche ce type, ainsi que l'historique de la tâche, et propose dans le filtre les types d'entrée du sprint ouvert (types supprimés inclus) en plus des types courants.
- Statut d'entrée des anciennes occurrences (TASK 177, règle par défaut, décision produit à valider) : les occurrences ajoutées en cours de sprint avant la TASK 122 n'avaient pas de statut d'entrée (`status_at_start` NULL). Une migration de données le renseigne : `todo` si c'est la première participation de la tâche (aucune occurrence de la tâche dans un sprint démarré plus tôt, sprints ordonnés par `started_at` puis id), sinon le `status_at_end` de la participation précédente (celle du sprint démarré juste avant), avec repli sur `todo` si ce `status_at_end` est NULL (cas anormal). Les lignes déjà renseignées ne sont pas touchées. La colonne devient ensuite NOT NULL (`statusAtStart` n'est plus nullable côté entité ni côté API). Le `down()` rend la colonne nullable et remet à NULL uniquement les lignes `added_after_start` antérieures à l'implémentation de la TASK 122 (`added_at` < 2026-11-09 15:31:10 UTC).
- Report des story points restants à la clôture (TASK 159, règle par défaut, décision produit à valider, option (a) « Report ») : à la clôture du sprint, les story points estimés des tâches non Done prennent la valeur des restants révisés saisis, dans la même transaction, sans réinitialiser les approbations (ce n'est pas une modification de contenu) ni toucher aux valeurs figées de l'occurrence (total initial, prévus). Une tâche Done garde son estimation. Justification : c'est le sens usuel des « restants révisés » ; une tâche approuvée ne perd pas ses approbations entre deux sprints ; l'édition d'une tâche ayant participé à un sprint clos étant verrouillée par `ClosedTaskLockRule`, l'alignement manuel n'est pas possible.
- Fichiers des commentaires (TASK 165, règle par défaut, décision produit à valider) : (1) un commentaire composé uniquement de fichiers est publiable : il est créé avec un contenu provisoire (un paragraphe listant les noms des fichiers), puis ce contenu est remplacé par les références des fichiers (image / pièce jointe) une fois ceux-ci téléversés, sans changement d'API ; un commentaire sans texte ni fichier reste refusé (EmptyCommentException) ; (2) le bouton Image / Fichier de l'éditeur de création crée un brouillon de commentaire : le commentaire existe côté serveur dès le premier fichier, visible des autres avec son contenu provisoire jusqu'à la publication, et n'est pas supprimé si l'utilisateur abandonne ; (3) chaque fichier demande sa propre confirmation d'anonymisation, y compris ceux du champ de fichiers séparé.

- Options de filtres adaptées à chaque vue (TASK 158, décision, choix par défaut) : (1) sur le backlog, cocher le statut Done inclut automatiquement les tâches terminées (la requête porte `includeDone=true`, la case « Afficher les tâches terminées » est cochée et désactivée) ; décocher Done rend à la case sa propre valeur. (2) Une valeur de filtre restaurée (sessionStorage) qui n'est plus dans les choix reste affichée cochée, libellée « #id (introuvable) », et se décoche. (3) Sur les sprints clôturés, les choix globaux sont complétés par les valeurs (projet, type d'entrée selon la TASK 168, assignés, équipe) des tâches du sprint ouvert (projet archivé, type supprimé, compte désactivé), conservées tant que la vue vit. (4) Un `teamIds` restauré est ignoré sur le backlog et le Kanban, où le filtre n'est pas proposé (ni envoyé, ni compté comme filtre actif). (5) Vue de réunion : les valeurs de query invalides (identifiant non entier strictement positif, statut inconnu) sont ignorées, les filtres actifs sont affichés (nom tiré du rapport, sinon l'identifiant) avec un lien « Voir sans filtre ».
- Démarrage de sprint : tâches sans story points obligatoires exclues (TASK 163, règle par défaut, décision produit à valider) : une tâche sélectionnée en violation `missing_required_story_points` (story points obligatoires pour le couple type/équipe, aucune valeur) est exclue du démarrage au lieu de le bloquer, quelle que soit sa valeur prévue : elle n'obtient aucune occurrence, reste inchangée (statut, backlog) et sa valeur prévue n'entre ni dans le total prévisionnel ni dans la vérification de capacité. L'écran de validation la liste comme exclue (`excludedTaskIds`) et laisse démarrer ; la réponse du démarrage renvoie `taskIds` (tâches retenues) et `excludedTaskIds`. Une tâche non Ready for work (`not_ready_for_work`, `refusedTaskIds`) refuse toujours le démarrage ; une sélection vide après exclusion est refusée (422). Mêmes verrous et même revérification au démarrage réel. L'étape de préparation (TASK 046/048) est inchangée : elle signale toujours `missing` pour une valeur prévue vide d'un type à story points obligatoires.
- Suppression d'un type sans remplacement (TASK 169, décision, 2026-11-16) : la suppression d'un type utilisé par aucune tâche (archivées incluses) le dissocie implicitement de toutes les équipes, archivées incluses, dans la même transaction, sans rien associer à la place. La règle de TASK 021 « refus tant que le type est associé à une équipe » est levée ; reste le 409 « still used by tasks » quand une tâche l'utilise (associations conservées, remplacement obligatoire). Les refus métier passent avant la confirmation (`confirmed`), et un refus de confirmation ne change rien. L'écran des types affiche aussi les équipes archivées (association signalée, règles et dissociation disponibles, aucune nouvelle association, TASK 022) et la boîte de suppression ne demande un remplacement que si des tâches utilisent le type.
- Démarrage de sprint : borne revérifiée au démarrage réel (TASK 164, règle par défaut, décision produit à valider) : au démarrage réel, sous les verrous existants, la liste de tâches envoyée doit être exactement la sélection de `SprintSelectionBound` sur le backlog courant de l'équipe, la borne étant la dernière tâche envoyée (dans l'ordre du backlog) ; sinon 409 `{"error"}` et rien n'est écrit. Le préfixe est strict : sauter une tâche, Ready for work ou non, est refusé aussi (ex. après un réordonnancement concurrent). Le contrôle est fait après les refus Ready for work et story points (une tâche non Ready envoyée garde son refus 422). Le endpoint de validation `sprint-start-validation` est inchangé.
- Robustesse des outils MCP (TASK 172, règle par défaut, décision produit à valider) : (1) les blancs Unicode (espaces insécables et autres séparateurs de catégorie Z) et les caractères de largeur nulle (U+200B, U+200C, U+200D, U+2060, U+FEFF) comptent comme vides, pour le DoD de `create_task`, le texte des commentaires et le commentaire de clôture de sprint (`PlainTextDocument::isBlank`) ; (2) `create_task` donne le même message pour une équipe inconnue et une équipe dont le développeur n'est pas membre (l'appartenance est vérifiée sous le verrou de l'équipe) ; (3) toute défaillance inattendue d'un outil MCP est une erreur d'outil générique « Internal error, the operation was not applied. », le détail étant journalisé sans les arguments ni le jeton.
- Réinitialisation du mot de passe limitée et profiler exclu de /mcp (TASK 173, règle par défaut, décision produit à valider) : `POST /api/password-resets` accepte au plus 3 demandes par email (normalisé : trim + minuscules) par 15 minutes et 10 demandes par minute par IP cliente ; au-delà, la demande est ignorée (aucun email, lien précédent conservé) et la réponse reste la même 202 (pas de 429, pas d’énumération). En dev et en test, le profiler ne collecte pas les requêtes `/mcp` (le jeton MCP du header `Authorization` n’y est jamais stocké). Justification : empêcher l’envoi illimité d’emails à un compte et l’invalidation répétée de son lien, sans changer le contrat de l’API.
- Outils MCP `get_task` et `start_task` (TASK 179, règle par défaut, décision produit à valider) : (1) `start_task` refuse une tâche d'une équipe dont le développeur du jeton n'est pas membre, avec le même message que `create_task` (« Team <id> is not one of your teams. »), l'appartenance étant lue en base sous le verrou de la ligne d'équipe (jamais depuis la collection chargée, éventuellement périmée) ; ce refus vient après les refus standard de la transition (bloquée, transition non permise, hors sprint actif) ; `finish_task` reste sans restriction d'équipe ; (2) `get_task` renvoie une vue MCP dédiée : plus de bloc `actions`, un booléen `inActiveSprint` et `availableTools`, la liste ordonnée des outils parmi `start_task` et `finish_task` qui réussiraient pour le développeur du jeton (mêmes règles que `McpTaskStart` et `McpTaskFinish`), et des pièces jointes (de la tâche et des commentaires) sans `url`, leur `id` étant l'argument de `get_attachment` ; le JSON de l'API REST est inchangé.
- Traduction des refus (TASK 188, décision) : l'API ajoute un `code` machine aux refus listés dans `docs/api.md` (« Codes des refus ») ; le frontend affiche un libellé français par code (`apiErrorLabel` de `frenchDisplay.ts`, avec le titre de la tâche quand l'écran le connaît) et garde le message du serveur en repli pour un code inconnu ; les badges « Ready for work » et « Blocked » s'affichent « Prête pour le travail » et « Bloquée », tandis que les noms de statut (To do, In progress, Done, Blocked comme statut, Not planned) restent ceux de la spécification ; le refus de la sélection de sprint garde le format de TASK 175 (titre de la tâche + texte du serveur), sans code.
- Clôture du sprint actif d'une équipe archivée (TASK 184, règle par défaut, décision produit à valider) : l'archivage d'une équipe qui a un sprint actif reste autorisé (option 2 retenue, au lieu de l'option 1 : refuser l'archivage par un 409). Le backend accepte déjà de lire, valider et clôturer ce sprint. Le backlog de l'équipe archivée lit l'état du sprint via `GET /api/sprints/team-options?includeArchived=1` (mêmes clés, équipes archivées incluses) et propose « Terminer sprint ». Le démarrage d'un sprint continue de ne lister que les équipes actives (sans `includeArchived`). Si l'état du sprint ne peut pas être chargé, le backlog reste affiché et un message « Impossible de charger l'état du sprint » est montré (au lieu d'un bouton masqué sans explication).
- Compteur d'approbations et approbations du créateur (TASK 195, règle par défaut, décision produit à valider) : `approvalCount` (Task JSON de l'API, vues MCP) et la liste `approvals` du détail et de `get_task` suivent la règle de Ready for work, seule source `ReadyForWork::countApprovals()` / `countedApprovers()` : développeurs distincts ayant approuvé, créateur exclu, comptes désactivés inclus. Aucune approbation du créateur n'existait en base de développement au 2026-11-18 : pas de migration de données ni de contrainte en base (un `CHECK` exigerait une colonne dénormalisée du créateur) ; `Task::approve()` continue de refuser l'approbation du créateur, et une ligne héritée éventuelle (insertion manuelle, restauration) est simplement ignorée par le compteur, la liste et le tag.
- Déblocage « Remplacer le premier assigné » : place du remplaçant (TASK 194, règle par défaut, décision produit à valider, option (a)) : le développeur non assigné qui débloque avec `replace_first` prend la position du premier assigné, qui est retiré (il reprend sa date d'assignation) ; les autres assignés gardent leur ordre. Exemple : [A, B, C] débloquée par D → [D, B, C], dans le détail comme dans l'occurrence figée à la clôture du sprint et le rapport de réunion ; un déblocage suivant par un autre non-assigné remplace donc D. Option écartée : (b) ajout du remplaçant en fin de liste. La boîte de déblocage annonce les conséquences selon le cas : déblocage simple pour un assigné (sans mention d'assignation), « Vous serez ajouté aux assignés. » pour `self`, « <premier assigné> sera retiré des assignés et remplacé par vous. » pour `replace_first`, quel que soit le nombre d'assignés.
- Carte bloquée du Kanban (TASK 199, règle par défaut, décision produit à valider) : le blocage n'étant pas une colonne (DoD 041), la carte d'une tâche bloquée reste dans la colonne de son statut ; c'est la carte elle-même qui remplace visuellement le statut par le blocage : fond et bordure gauche rouges (classe `kanban-card--blocked`, `data-blocked="true"`), badge « Bloquée » en tête de carte avant le titre, pas de badge « Prête pour le travail ». La carte n'affiche jamais de nom de statut (le statut n'est donné que par l'en-tête de colonne). Les commentaires de clôture de sprint (`sprintOccurrence` non nul) ne proposent ni Modifier ni Supprimer, même à leur auteur, et l'éditeur d'une tâche existante n'annonce jamais la création d'un projet (« Projet inconnu : choisissez un projet existant. », cf. TASK 148), sans changement d'API.
- Email de réinitialisation envoyé en synchrone (TASK 191, règle par défaut, décision produit à valider) : `POST /api/password-resets` reste asynchrone (la demande `RequestPasswordReset` passe par `async`, la réponse HTTP ne change pas), mais le handler envoie l'email sur le transport `sync` (en-tête `X-Bus-Transport`), comme les invitations (TASK 133). Le jeton en clair n'est donc plus jamais stocké dans `messenger_messages` ; un échec SMTP remonte dans le handler (nouvelles tentatives puis file `failed`, qui ne garde que la demande, c'est-à-dire l'email du compte, pas le lien). L'email part toujours avant l'invalidation des anciens liens : un échec d'envoi laisse le lien précédent valide. Justification : un accès en lecture à la base ne donne plus un lien de réinitialisation valide une heure.
- La réactivation ne restaure pas les sessions (TASK 191, règle par défaut, décision produit à valider) : `Developer` porte une version de session (`session_version`), incrémentée à la désactivation et au changement de mot de passe, sérialisée en session et comparée par `isEqualTo()`. Une session ouverte avant une désactivation reste refusée après la réactivation : une nouvelle connexion est nécessaire (le jeton MCP, lui, est restauré). Les sessions antérieures à cette version sont refusées. Le mot de passe fait seulement d'espaces est refusé (422) à l'acceptation d'une invitation et à la réinitialisation, comme dans l'interface ; la valeur stockée n'est pas « trimée ».
- Fichiers et projets orphelins (TASK 197, règle par défaut, décision produit à valider) : (1) un `PATCH /api/tasks/{id}` qui porte la description ou le DoD supprime (ligne, puis fichier après le commit) les pièces jointes de contexte `description` / `dod` de la tâche que ni la description, ni le DoD, ni un commentaire ne référencent ; (2) « Annuler » dans l'éditeur de tâche abandonne les fichiers téléversés pendant la session via `POST /api/tasks/{id}/attachments/discard` (seules les pièces jointes non référencées de contexte description / DoD de la tâche sont supprimées, les autres ids sont ignorés), et après un enregistrement l'éditeur abandonne de même les fichiers de la session absents du contenu enregistré ; (3) ce nettoyage n'est pas une modification de contenu : il ne réinitialise jamais les approbations (la modification du contenu enregistré suit, elle, les règles de TASK 031 ; la suppression explicite d'une pièce jointe aussi) ; (4) la réponse 201 de `POST /api/tasks` indique `projectCreated` ; quand le brouillon de « Nouvelle tâche » a créé le projet, l'annulation supprime le brouillon puis ce projet (`DELETE /api/projects/{id}`), un refus (projet référencé par une autre tâche ou figé par un sprint clos) étant ignoré silencieusement. Limite connue : un fichier téléversé dans une session d'édition encore ouverte est supprimé si un autre utilisateur enregistre entre-temps la description ou le DoD de la même tâche ; l'enregistrement de la première session est alors refusé (référence inconnue).
- MCP : sprint actif d'une équipe archivée, désactivation et journaux (TASK 200, règle par défaut, décision produit à valider, option (a)) : `list_available_tasks` prend en compte toutes les équipes du développeur, archivées comprises ; les tâches To do non assignées et non bloquées du sprint actif d'une équipe archivée (gardé jusqu'à sa clôture, TASK 184) sont listées, démarrables par `start_task` et annoncées par `get_task` (`availableTools`). Une seule règle pour les trois outils : équipe du développeur, archivée ou non, sprint actif. Option écartée : (b) exclure partout les équipes archivées. `create_task`, `add_comment` et `finish_task` relisent en base, sous les verrous de l'écriture, que le développeur du jeton est toujours actif (`InactiveDeveloperException`, rien n'est écrit). Une défaillance inattendue d'un outil est journalisée sans l'exception brute : classe, code et trace sans arguments de chaque exception de la chaîne ; les messages des exceptions DBAL/PDO (qui reprennent les valeurs, `DETAIL: Key (...)=(...)`) sont remplacés par leur SQLSTATE. Toutes les méthodes de `/mcp` exigent le jeton, `OPTIONS` compris (un preflight CORS sans `Authorization` reçoit 401) : aucun client actuel n'en a besoin, `docs/mcp.md` corrigé.
- CLI npm client du serveur MCP (TASK 201 à 206, règle par défaut, décision produit à valider) : les agents qui ont un shell (Claude Code, Codex…) disposent d'une commande `kanbai` (paquet npm privé `@kanbai/cli`, dossier `cli/`, Node ≥ 20, installé par `npm install -g ./cli` ou une archive `npm pack`, sans publication sur un registre). Ce n'est pas un nouveau backend : chaque commande appelle un outil MCP existant sur `POST /mcp` avec le jeton MCP personnel du développeur (mêmes règles métier, mêmes refus) ; le serveur MCP reste inchangé et reste la voie des clients sans shell (Claude Desktop, claude.ai). Le CLI n'ajoute que des commodités côté client : Markdown converti en TipTap (et l'inverse en lecture ; tableaux, images par URL et liens non http(s)/mailto refusés avant l'appel), chemins de fichiers locaux au lieu du base64, sortie texte compacte en anglais ou `--json`, codes de sortie 0 (succès) / 1 (refus métier) / 2 (usage) / 3 (serveur, authentification, connexion). Configuration : `--url`/`--token`, puis `KANBAI_URL`/`KANBAI_TOKEN`, puis un fichier de configuration (0600 hors Windows) ; le jeton n'est jamais affiché. Documentation : `docs/cli.md`, `cli/README.md`, consignes pour agents `cli/AGENT.md`.
- `create_task` : fichier référencé par la description et le DoD (règle par défaut, décision produit à valider) : un même `fileIndex` peut être référencé par les deux documents ; le fichier est envoyé une fois, mais stocké une fois par contexte (deux pièces jointes, contextes `description` et `dod`, deux copies stockées), chaque document étant réécrit avec l'`attachmentId` de son propre contexte. C'est ce que produit l'interface quand le même fichier est inséré dans les deux éditeurs (un téléversement par éditeur) ; le modèle reste inchangé (une pièce jointe a un seul contexte : réinitialisation des approvals, suppression, validation `RichTextValidator` et DoD figé après création s'appliquent à chacune). Option écartée : une seule pièce jointe partagée par les deux documents (deux contextes pour une pièce jointe). Les autres refus sont inchangés (index hors limites, base64 invalide, référence `attachmentId` directe) et un refus ne laisse rien, fichiers stockés compris. Le CLI donne désormais un seul index par chemin dans tout l'appel (description, DoD et `--file`) : un fichier cité par les deux documents n'est envoyé qu'une fois, un fichier passé en `--file` et cité dans un document est seulement référencé (pas de pièce jointe directe en plus).
- Commentaire de clôture d'une tâche sans story points prévus (décision produit) : une tâche ajoutée après le démarrage (`addedAfterStart`), ou présente dès le démarrage mais sans story points prévus, n'exige pas de commentaire à la clôture quand ses story points changent, l'écart avec son total initial étant attendu (`SprintClosingRule::commentRequired()`). `storyPointsModified` signale toujours l'écart ; la page de clôture n'affiche pas de champ commentaire pour ces tâches. Les tâches planifiées gardent la règle des TASK 053, 123 et 178.
- Réalisés pré-rempli à 0 pour une tâche encore « To do » à la clôture (décision produit) : sur la page de clôture, le champ « Réalisés » d'une tâche dont le statut est `todo` démarre à 0 (rien n'a été fait), modifiable ; seul le restant reste à saisir. Le pré-remplissage est côté interface : la règle serveur et l'API sont inchangées (une valeur absente reste refusée).
- Bouton « Vérifier le sprint » supprimé (décision produit) : la page de clôture fait vérifier par le serveur (`closing-validation`) les valeurs initiales (pré-remplies) puis chaque modification ; « Terminer sprint » est toujours affiché, désactivé tant que la dernière vérification n'accepte pas la saisie (`canClose`), et redevient désactivé à chaque modification jusqu'à la réponse. La vérification des valeurs initiales ne surligne rien : les champs ne sont surlignés qu'à partir de la première modification. Quand une réponse masque un champ commentaire, la saisie est renvoyée sans ce commentaire, de sorte que la clôture envoie toujours les valeurs affichées. La clôture reste confirmée et le serveur revérifie tout.
