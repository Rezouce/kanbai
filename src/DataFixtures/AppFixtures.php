<?php

namespace App\DataFixtures;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\EventListener\SeedStorageCleanupListener;
use App\Service\Comment\Comments;
use App\Service\Developer\AccountActivation;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\TeamSelection;
use App\Service\Project\ProjectManagement;
use App\Service\Sprint\SprintClosing;
use App\Service\Sprint\SprintStart;
use App\Service\Task\TaskApprovals;
use App\Service\Task\TaskAssignments;
use App\Service\Task\TaskBlocking;
use App\Service\Task\TaskCreation;
use App\Service\Task\TaskCreationCommand;
use App\Service\Task\TaskStatusTransition;
use App\Service\TaskType\TaskTypeManagement;
use App\Service\TaskType\TeamTaskTypeAssociation;
use App\Service\TaskType\TeamTaskTypeRules;
use App\Service\Team\TeamManagement;
use App\Service\Team\TeamMembership;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Demo data for the dev database: `bin/console doctrine:fixtures:load` empties the database, then
 * replays this scenario. Everything goes through the use cases (registration, task creation,
 * approvals, sprint start and closing...), so the data follows the business rules.
 *
 * - 6 accounts @kanbai.test, password DEMO_PASSWORD; Fabien is deactivated.
 * - Team "Régalien": a closed sprint (dated three to two weeks ago), an active sprint (started
 *   ten days ago, tasks in every status, one blocked) and a backlog (ready and not ready tasks).
 * - Team "Plateforme": a backlog only, ready to start its first sprint.
 * - An archived team and an archived project.
 */
final class AppFixtures extends Fixture
{
    /** At least 12 characters, like any password of the application. */
    public const string DEMO_PASSWORD = 'kanbai-demo1';

    /** @var array<string, Developer> */
    private array $developers = [];

    /** @var array<string, TaskType> */
    private array $types = [];

    /** @var array<string, Project> */
    private array $projects = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DeveloperRegistration $registration,
        private readonly AccountActivation $activation,
        private readonly TeamSelection $teamSelection,
        private readonly TeamManagement $teams,
        private readonly TeamMembership $membership,
        private readonly ProjectManagement $projectManagement,
        private readonly TaskTypeManagement $taskTypes,
        private readonly TeamTaskTypeAssociation $associations,
        private readonly TeamTaskTypeRules $rules,
        private readonly TaskCreation $taskCreation,
        private readonly TaskApprovals $approvals,
        private readonly TaskAssignments $assignments,
        private readonly TaskStatusTransition $transitions,
        private readonly TaskBlocking $blocking,
        private readonly Comments $comments,
        private readonly SprintStart $sprintStart,
        private readonly SprintClosing $sprintClosing,
        private readonly SeedStorageCleanupListener $storageCleanup,
    ) {
    }

    public function load(ObjectManager $manager): void
    {
        $this->loadDevelopers();
        $this->loadTaskTypes();
        $this->loadProjects();
        $this->loadRegalien();
        $this->loadPlateforme();
        $this->loadArchives();
        $this->storageCleanup->fixturesLoaded();
    }

    private function loadDevelopers(): void
    {
        foreach ([
            'alice' => 'Alice Martin',
            'bruno' => 'Bruno Petit',
            'chloe' => 'Chloé Durand',
            'david' => 'David Moreau',
            'emma' => 'Emma Leroy',
            'fabien' => 'Fabien Garnier',
        ] as $login => $name) {
            $this->developers[$login] = $this->registration->register($login.'@kanbai.test', $name, self::DEMO_PASSWORD);
        }

        $this->activation->deactivate($this->dev('fabien'), $this->dev('alice'));
    }

    private function loadTaskTypes(): void
    {
        foreach (['Fonctionnalité', 'Bug', 'Dette technique', 'Support'] as $name) {
            $this->types[$name] = $this->taskTypes->create($name);
        }
    }

    private function loadProjects(): void
    {
        foreach ([
            'Portail client' => 'https://portail.example.test',
            'API Facturation' => 'https://git.example.test/facturation-api',
            'Application mobile' => null,
        ] as $name => $url) {
            $this->projects[$name] = $this->projectManagement->create($name, $url);
        }
    }

    private function loadRegalien(): void
    {
        $team = $this->team('Régalien', ['alice', 'bruno', 'chloe'], [
            'Fonctionnalité' => [2, true],
            'Bug' => [1, true],
            'Dette technique' => [2, true],
            'Support' => [0, false],
        ]);
        $this->teamSelection->select($this->dev('alice'), $team);
        $this->teamSelection->select($this->dev('bruno'), $team);

        // Sprint 1 (closed): three tasks done, one in progress and one not started, carried over.
        $sso = $this->task($team, 'Connexion SSO via l\'annuaire de l\'entreprise', 'Fonctionnalité', 'Portail client', 'alice', 5, ['bruno', 'chloe']);
        $csv = $this->task($team, 'Corriger l\'export CSV des factures (séparateur décimal)', 'Bug', 'API Facturation', 'bruno', 2, ['alice']);
        $profile = $this->task($team, 'Page de profil du client', 'Fonctionnalité', 'Portail client', 'chloe', 3, ['alice', 'bruno']);
        $phpunit = $this->task($team, 'Migrer la suite de tests vers PHPUnit 13', 'Dette technique', 'API Facturation', 'bruno', 3, ['alice', 'chloe']);
        $notification = $this->task($team, 'Notification par e-mail à l\'émission d\'une facture', 'Fonctionnalité', 'API Facturation', 'alice', 3, ['bruno', 'chloe']);

        $sprint1 = $this->sprintStart->start($team->getId() ?? 0, [
            $notification->getId() => 3.0,
            $phpunit->getId() => 3.0,
            $profile->getId() => 3.0,
            $csv->getId() => 2.0,
            $sso->getId() => 5.0,
        ], confirmMissingStoryPoints: true, confirmCapacityWarning: true);

        $this->done($sso, 'alice', ['bruno']);
        $this->done($csv, 'bruno');
        $this->done($profile, 'chloe');
        $this->move($phpunit, TaskStatus::InProgress, 'bruno');
        $this->comment($phpunit, 'bruno', 'Les tests fonctionnels passent, il reste les tests d\'intégration qui utilisent encore les anciennes assertions.');
        $this->comment($sso, 'chloe', 'Testé avec un compte de l\'annuaire de recette : OK.');

        $this->sprintClosing->close($team->getId() ?? 0, [
            $sso->getId() => ['done' => 5.0, 'remaining' => null],
            $csv->getId() => ['done' => 2.0, 'remaining' => null],
            $profile->getId() => ['done' => 3.0, 'remaining' => null],
            $phpunit->getId() => ['done' => 1.0, 'remaining' => 3.0, 'comment' => 'Plus de tests à migrer que prévu.'],
            $notification->getId() => ['done' => 0.0, 'remaining' => 3.0, 'comment' => 'Pas commencée, priorité donnée au SSO.'],
        ], $this->dev('alice'));
        $this->backdate($sprint1, '-24 days', '-11 days');

        // Sprint 2 (active): new tasks on top of the carried-over ones.
        $invoices = $this->task($team, 'Historique des factures dans le portail', 'Fonctionnalité', 'Portail client', 'chloe', 5, ['alice', 'bruno']);
        $timeout = $this->task($team, 'Délai d\'expiration de session trop court', 'Bug', 'Portail client', 'alice', 1, ['chloe']);
        $pdf = $this->task($team, 'Génération des factures en PDF/A', 'Fonctionnalité', 'API Facturation', 'bruno', 8, ['alice', 'chloe']);
        $access = $this->task($team, 'Ouvrir un accès de recette au service comptable', 'Support', 'API Facturation', 'alice', null, []);
        $logs = $this->task($team, 'Centraliser les logs applicatifs', 'Dette technique', 'API Facturation', 'chloe', 2, ['alice', 'bruno']);

        $sprint2 = $this->sprintStart->start($team->getId() ?? 0, [
            $logs->getId() => 2.0,
            $access->getId() => null,
            $pdf->getId() => 8.0,
            $timeout->getId() => 1.0,
            $invoices->getId() => 5.0,
            $notification->getId() => 3.0,
            $phpunit->getId() => 2.0,
        ], confirmMissingStoryPoints: true, confirmCapacityWarning: true);
        $this->backdate($sprint2, '-10 days');

        $this->done($phpunit, 'bruno');
        $this->done($timeout, 'chloe');
        $this->done($access, 'alice');
        $this->move($invoices, TaskStatus::InProgress, 'chloe');
        $this->assignments->assignSelf($invoices, $this->dev('alice'));
        $this->move($pdf, TaskStatus::InProgress, 'bruno');
        $this->blocking->block($pdf, $this->dev('bruno'), 'En attente du certificat de signature fourni par la DSI.');
        $this->comment($pdf, 'alice', 'J\'ai relancé la DSI, réponse attendue jeudi.');
        $this->comment($invoices, 'bruno', 'Penser à paginer : certains clients ont plus de 500 factures.');

        // Backlog: ready tasks first (top), then tasks still waiting for approvals.
        $this->task($team, 'Mode sombre du portail', 'Fonctionnalité', 'Portail client', 'bruno', null, []);
        $this->task($team, 'Arrondis incorrects sur les avoirs', 'Bug', 'API Facturation', 'chloe', 2, []);
        $this->task($team, 'Mettre à jour Symfony en 8.2', 'Dette technique', 'API Facturation', 'alice', 3, ['bruno']);
        $this->task($team, 'Export comptable mensuel', 'Fonctionnalité', 'API Facturation', 'alice', 5, ['bruno', 'chloe']);
        $this->task($team, 'Réinitialisation du mot de passe client', 'Fonctionnalité', 'Portail client', 'bruno', 3, ['alice', 'chloe']);
        $this->task($team, 'Former le support aux nouveaux écrans', 'Support', 'Portail client', 'chloe', null, []);
    }

    private function loadPlateforme(): void
    {
        $team = $this->team('Plateforme', ['david', 'emma', 'alice'], [
            'Fonctionnalité' => [2, true],
            'Bug' => [1, true],
            'Dette technique' => [1, false],
        ]);
        $this->teamSelection->select($this->dev('david'), $team);
        $this->teamSelection->select($this->dev('emma'), $team);

        $this->task($team, 'Notifications push', 'Fonctionnalité', 'Application mobile', 'emma', 8, []);
        $this->task($team, 'Supprimer l\'ancienne API v1', 'Dette technique', 'Application mobile', 'david', null, ['emma']);
        $this->task($team, 'Plantage au démarrage sur Android 12', 'Bug', 'Application mobile', 'emma', 2, ['david']);
        $this->task($team, 'Écran de connexion biométrique', 'Fonctionnalité', 'Application mobile', 'david', 5, ['emma', 'alice']);
        $this->task($team, 'Liste des factures hors ligne', 'Fonctionnalité', 'Application mobile', 'emma', 3, ['david', 'alice']);
    }

    private function loadArchives(): void
    {
        // A team without sprint nor task cannot be archived (only deleted): it gets a task first.
        $project = $this->projectManagement->create('Ancien extranet');
        $this->projects['Ancien extranet'] = $project;
        $team = $this->team('Ancienne équipe Extranet', ['david'], ['Bug' => [1, true]]);
        $this->task($team, 'Lien mort dans le pied de page', 'Bug', 'Ancien extranet', 'david', 1, []);
        $this->teams->archive($team);
        $this->projectManagement->archive($project);
    }

    /**
     * @param list<string>                    $members
     * @param array<string, array{int, bool}> $typeRules type name => [required approvals, story points required]
     */
    private function team(string $name, array $members, array $typeRules): Team
    {
        $team = $this->teams->create($name);
        foreach ($members as $member) {
            $this->membership->add($team, $this->dev($member));
        }
        foreach ($typeRules as $type => [$requiredApprovals, $storyPointsRequired]) {
            $this->associations->associate($team, $this->types[$type], $this->dev($members[0]));
            $this->rules->update($team, $this->types[$type], $requiredApprovals, $storyPointsRequired);
        }

        return $team;
    }

    /**
     * Creates a task on top of the backlog of the team, approved by $approvers.
     *
     * @param list<string> $approvers
     */
    private function task(Team $team, string $title, string $type, string $project, string $creator, ?float $storyPoints, array $approvers): Task
    {
        $task = $this->taskCreation->create($this->dev($creator), new TaskCreationCommand(
            title: $title,
            teamId: $team->getId() ?? 0,
            typeId: $this->types[$type]->getId() ?? 0,
            projectId: $this->projects[$project]->getId(),
            description: self::doc('Contexte : '.$title.'.', 'Voir avec l\'équipe pour le détail du besoin.'),
            dod: self::list('Code relu', 'Tests automatisés à jour', 'Déployé en recette'),
            storyPoints: $storyPoints,
        ));
        foreach ($approvers as $approver) {
            $this->approvals->approve($task, $this->dev($approver));
        }

        return $task;
    }

    private function move(Task $task, TaskStatus $status, string $actor): void
    {
        $this->transitions->transition($task, $status, $this->dev($actor));
    }

    /**
     * (To do ->) In progress (assigns $actor) -> Done, with the extra assignees.
     *
     * @param list<string> $pairs
     */
    private function done(Task $task, string $actor, array $pairs = []): void
    {
        if (TaskStatus::ToDo === $task->getStatus()) {
            $this->move($task, TaskStatus::InProgress, $actor);
        }
        foreach ($pairs as $pair) {
            $this->assignments->assignSelf($task, $this->dev($pair));
        }
        $this->move($task, TaskStatus::Done, $actor);
    }

    private function comment(Task $task, string $author, string $text): void
    {
        $this->comments->add($task, $this->dev($author), self::doc($text));
    }

    /**
     * The use cases date everything "now": moves the sprint and its occurrences into the past.
     */
    private function backdate(Sprint $sprint, string $startedAt, ?string $endedAt = null): void
    {
        $connection = $this->entityManager->getConnection();
        $utc = new \DateTimeZone('UTC');
        $start = new \DateTimeImmutable($startedAt, $utc);
        $end = null === $endedAt ? null : new \DateTimeImmutable($endedAt, $utc);
        $date = UtcDateTimeImmutableMicroType::NAME;
        $connection->executeStatement(
            'UPDATE sprint SET started_at = ?, ended_at = ? WHERE id = ?',
            [$start, $end, $sprint->getId()],
            [$date, $date, Types::INTEGER],
        );
        $connection->executeStatement(
            'UPDATE sprint_occurrence SET added_at = ? WHERE sprint_id = ?',
            [$start, $sprint->getId()],
            [$date, Types::INTEGER],
        );
        $this->entityManager->refresh($sprint);
    }

    private function dev(string $login): Developer
    {
        return $this->developers[$login];
    }

    /**
     * @return array<string, mixed>
     */
    private static function doc(string ...$paragraphs): array
    {
        return ['type' => 'doc', 'content' => array_map(
            static fn (string $text): array => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]],
            $paragraphs,
        )];
    }

    /**
     * @return array<string, mixed>
     */
    private static function list(string ...$items): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'bulletList', 'content' => array_map(
            static fn (string $text): array => ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]],
            $items,
        )]]];
    }
}
