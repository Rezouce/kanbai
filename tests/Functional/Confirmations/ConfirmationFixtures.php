<?php

namespace App\Tests\Functional\Confirmations;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Fixtures shared by the TASK 071 confirmation tests (sensitive operations validated by the
 * backend). Every fixture is created through the entities, as the existing functional tests do.
 *
 * The snapshot() helpers read the stored rows: a refused request must leave them strictly equal.
 */
trait ConfirmationFixtures
{
    private const string CONFIRMATION_PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    /** @var list<string> */
    private array $temporaryFiles = [];

    private function bootConfirmationClient(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    private function removeConfirmationTemporaryFiles(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->temporaryFiles = [];
    }

    private function unique(): string
    {
        return $this->suffix.' '.bin2hex(random_bytes(3));
    }

    /**
     * A team with one associated type. The association requires no approval and the story
     * points rule is given by $storyPointsRequired.
     *
     * @return array{Team, TaskType}
     */
    private function newTeam(bool $storyPointsRequired = false): array
    {
        $team = new Team('Confirm team '.$this->unique());
        $type = new TaskType('Confirm type '.$this->unique());
        $em = $this->entityManager();
        $em->persist($team);
        $em->persist($type);
        $this->associate($team, $type, $storyPointsRequired);
        $em->flush();

        return [$team, $type];
    }

    private function associate(Team $team, TaskType $type, bool $storyPointsRequired = false): TeamTaskType
    {
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $this->entityManager()->persist($association);

        return $association;
    }

    /**
     * Makes $developer a member of $team (required to associate or dissociate its task types).
     */
    private function joinTeam(Team $team, Developer $developer): void
    {
        $team->addMember($this->managed($developer));
        $this->entityManager()->flush();
    }

    /**
     * A task of $team and $type. $sprint, when given, adds the task to it (planned occurrence);
     * $assignees and $blockedBy are recorded as the entity methods do.
     *
     * @param list<Developer> $assignees
     */
    private function persistTask(
        Team $team,
        TaskType $type,
        Developer $creator,
        ?float $storyPoints = null,
        int $position = 0,
        array $assignees = [],
        ?Developer $blockedBy = null,
        ?Sprint $sprint = null,
        string $title = 'Confirmation task',
    ): Task {
        $em = $this->entityManager();
        $project = new Project('Confirm project '.$this->unique());
        $task = new Task($title, $project, $team, $type, $this->managed($creator));
        $task->setBacklogPosition($position);
        $task->setStoryPoints($storyPoints);
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        if (null !== $blockedBy) {
            $task->block($this->managed($blockedBy), 'Waiting for the vendor');
        }
        $em->persist($project);
        $em->persist($task);
        if (null !== $sprint) {
            $em->persist(SprintOccurrence::planned($this->managedSprint($sprint), $task, $storyPoints));
        }
        $em->flush();

        return $task;
    }

    private function persistSprint(Team $team, int $number, bool $closed = false): Sprint
    {
        $sprint = new Sprint($team, $number, 'Sprint '.$number.' '.$this->unique());
        if ($closed) {
            $sprint->close();
        }
        $this->entityManager()->persist($sprint);
        $this->entityManager()->flush();

        return $sprint;
    }

    /**
     * A closed sprint, ended at $endedAt, whose tasks were Done with the given story points.
     * Used as capacity history: the average of the done story points drives the warning.
     *
     * @param list<float> $doneByTask
     */
    private function closedSprintWithDone(Team $team, TaskType $type, Developer $creator, string $endedAt, array $doneByTask): void
    {
        $em = $this->entityManager();
        $sprint = new Sprint($team, 1, 'History '.$this->unique(), new \DateTimeImmutable($endedAt)->modify('-14 days'));
        $em->persist($sprint);
        $em->flush();
        foreach ($doneByTask as $done) {
            $task = $this->persistTask($team, $type, $creator, 8.0, 1000);
            $occurrence = SprintOccurrence::planned($this->managedSprint($sprint), $task, 8.0);
            $occurrence->recordClosing(TaskStatus::Done, $done, null);
            $em->persist($occurrence);
        }
        $sprint->close(new \DateTimeImmutable($endedAt));
        $em->flush();
    }

    /**
     * Everything a refused request must leave untouched: the task row, its assignments, its
     * blockages, its attachments and its sprint occurrences.
     *
     * @return array<string, mixed>
     */
    private function snapshot(Task $task): array
    {
        $connection = $this->connection();
        $id = (int) $task->getId();

        return [
            'task' => $connection->fetchAssociative('SELECT * FROM task WHERE id = ?', [$id]),
            'assignments' => $connection->fetchAllAssociative('SELECT * FROM task_assignment WHERE task_id = ? ORDER BY id', [$id]),
            'blockages' => $connection->fetchAllAssociative('SELECT * FROM blockage WHERE task_id = ? ORDER BY id', [$id]),
            'attachments' => $connection->fetchAllAssociative('SELECT * FROM attachment WHERE task_id = ? ORDER BY id', [$id]),
            'occurrences' => $this->entityManager()->getRepository(SprintOccurrence::class)->count(['task' => $id]),
        ];
    }

    private function countRows(string $sql, int $id): int
    {
        return (int) $this->connection()->fetchOne($sql, [$id]);
    }

    private function upload(string $content, string $originalName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-071-upload-');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $originalName, null, null, true);
    }

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::CONFIRMATION_PASSWORD);
    }

    private function loginAs(string $email): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => self::CONFIRMATION_PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    private function managed(Developer $developer): Developer
    {
        if ($this->entityManager()->contains($developer)) {
            return $developer;
        }
        $managed = $this->entityManager()->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function managedSprint(Sprint $sprint): Sprint
    {
        if ($this->entityManager()->contains($sprint)) {
            return $sprint;
        }
        $managed = $this->entityManager()->find(Sprint::class, $sprint->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array<mixed>
     */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
