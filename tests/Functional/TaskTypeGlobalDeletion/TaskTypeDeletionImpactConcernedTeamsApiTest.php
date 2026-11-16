<?php

namespace App\Tests\Functional\TaskTypeGlobalDeletion;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 128: the deletion impact lists every team which will receive the replacement, i.e. the
 * union of the teams associated with the type AND of the teams having tasks of it without being
 * associated with it (the global deletion associates the replacement with both, TASK 129 rule:
 * implicit dissociation, automatic association of the replacement).
 *
 * GET /api/task-types/{id}/deletion-impact
 *   -> 200 {"taskCount": int, "teams": [{"id": int, "name": string, "archived": bool,
 *           "associated": bool, "taskCount": int}]}
 *      taskCount: every task using the type (all teams, all statuses, archived included);
 *      teams: every team associated with the type OR having tasks of it (archived teams
 *        included), ordered by name then id; "associated": whether the team is associated with
 *        the deleted type (false: tasks only); "taskCount": the tasks of the type in that team
 *        (all statuses, archived included), i.e. the tasks which will be reassigned there.
 *      The sum of teams[].taskCount equals taskCount (every task belongs to a team).
 */
final class TaskTypeDeletionImpactConcernedTeamsApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testTheImpactListsAssociatedTeamsAndTeamsWithTasksButNoAssociation(): void
    {
        $alice = $this->login();
        $alpha = $this->persistTeam('Alpha');            // associated, 2 tasks
        $bravo = $this->persistTeam('Bravo');            // tasks only (3), another type associated
        $charlie = $this->persistTeam('Charlie');        // associated, no task
        $delta = $this->persistTeam('Delta', true);      // archived, tasks only (1, archived)
        $echo = $this->persistTeam('Echo', true);        // archived, associated, 1 archived task
        $unrelated = $this->persistTeam('Foxtrot');      // other type only
        $old = $this->persistType('Old');
        $other = $this->persistType('Other');
        $this->persistAssociation($alpha, $old);
        $this->persistAssociation($bravo, $other);
        $this->persistAssociation($charlie, $old);
        $this->persistAssociation($echo, $old);
        $this->persistAssociation($unrelated, $other);
        $this->persistTask($alpha, $old, $alice);
        $this->setTaskStatus($this->persistTask($alpha, $old, $alice), 'in_progress');
        $this->persistTask($bravo, $old, $alice);
        $this->setTaskStatus($this->persistTask($bravo, $old, $alice), 'done');
        $this->setTaskStatus($this->persistTask($bravo, $old, $alice, true), 'done');
        $this->persistTask($bravo, $other, $alice);
        $this->persistTask($delta, $old, $alice, true);
        $this->persistTask($echo, $old, $alice, true);
        $this->persistTask($unrelated, $other, $alice);

        $this->client->request('GET', '/api/task-types/'.$old->getId().'/deletion-impact');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $impact = $this->responseJson();
        self::assertSame([
            'taskCount' => 7,
            'teams' => [
                ['id' => $alpha->getId(), 'name' => 'Alpha '.$this->suffix, 'archived' => false, 'associated' => true, 'taskCount' => 2],
                ['id' => $bravo->getId(), 'name' => 'Bravo '.$this->suffix, 'archived' => false, 'associated' => false, 'taskCount' => 3],
                ['id' => $charlie->getId(), 'name' => 'Charlie '.$this->suffix, 'archived' => false, 'associated' => true, 'taskCount' => 0],
                ['id' => $delta->getId(), 'name' => 'Delta '.$this->suffix, 'archived' => true, 'associated' => false, 'taskCount' => 1],
                ['id' => $echo->getId(), 'name' => 'Echo '.$this->suffix, 'archived' => true, 'associated' => true, 'taskCount' => 1],
            ],
        ], $impact);
        self::assertSame($impact['taskCount'], array_sum(array_column($impact['teams'], 'taskCount')));
    }

    /** Reproduction of the audit: type used by a task of team B without association to B. */
    public function testATeamWithTasksOfTheTypeButNoAssociationIsListed(): void
    {
        $alice = $this->login();
        $a = $this->persistTeam('A');
        $b = $this->persistTeam('B');
        $old = $this->persistType('Old');
        $this->persistAssociation($a, $old);
        $this->persistTask($b, $old, $alice);

        $this->client->request('GET', '/api/task-types/'.$old->getId().'/deletion-impact');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            'taskCount' => 1,
            'teams' => [
                ['id' => $a->getId(), 'name' => 'A '.$this->suffix, 'archived' => false, 'associated' => true, 'taskCount' => 0],
                ['id' => $b->getId(), 'name' => 'B '.$this->suffix, 'archived' => false, 'associated' => false, 'taskCount' => 1],
            ],
        ], $this->responseJson());
    }

    public function testATypeUsedOnlyByTasksWithoutAnyAssociationListsTheirTeams(): void
    {
        $alice = $this->login();
        $zulu = $this->persistTeam('Zulu');
        $mike = $this->persistTeam('Mike');
        $old = $this->persistType('Old');
        $this->persistTask($zulu, $old, $alice);
        $this->persistTask($mike, $old, $alice, true);
        $this->persistTask($mike, $old, $alice);

        $this->client->request('GET', '/api/task-types/'.$old->getId().'/deletion-impact');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            'taskCount' => 3,
            'teams' => [
                ['id' => $mike->getId(), 'name' => 'Mike '.$this->suffix, 'archived' => false, 'associated' => false, 'taskCount' => 2],
                ['id' => $zulu->getId(), 'name' => 'Zulu '.$this->suffix, 'archived' => false, 'associated' => false, 'taskCount' => 1],
            ],
        ], $this->responseJson());
    }

    /** The impact announces exactly the teams which hold the replacement after the deletion. */
    public function testTheListedTeamsAreExactlyTheTeamsHoldingTheReplacementAfterDeletion(): void
    {
        $alice = $this->login();
        $associated = $this->persistTeam('Associated');
        $tasksOnly = $this->persistTeam('Tasks only');
        $unrelated = $this->persistTeam('Unrelated');
        $old = $this->persistType('Old');
        $replacement = $this->persistType('Replacement');
        $other = $this->persistType('Other');
        $this->persistAssociation($associated, $old);
        $this->persistAssociation($unrelated, $other);
        $this->persistTask($tasksOnly, $old, $alice);

        $this->client->request('GET', '/api/task-types/'.$old->getId().'/deletion-impact');
        self::assertResponseStatusCodeSame(200);
        $listed = array_column($this->responseJson()['teams'], 'id');

        $this->client->jsonRequest('DELETE', '/api/task-types/'.$old->getId(), ['replacementTaskTypeId' => $replacement->getId(), 'confirmed' => true]);
        self::assertResponseStatusCodeSame(204);

        $holding = array_map('intval', $this->connection()->fetchFirstColumn(
            'SELECT a.team_id FROM team_task_type a JOIN team t ON t.id = a.team_id WHERE a.task_type_id = ? ORDER BY t.name, t.id',
            [$replacement->getId()],
        ));
        self::assertSame([$associated->getId(), $tasksOnly->getId()], $listed);
        self::assertSame($listed, $holding);
    }

    // ---------------------------------------------------------------- helpers

    private function login(): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $developer = $registration->register('alice@example.com', 'Developer', self::PASSWORD);

        $this->client->jsonRequest('POST', '/api/login', ['email' => 'alice@example.com', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);

        return $developer;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function persist(object $entity): object
    {
        $this->entityManager()->persist($entity);
        $this->entityManager()->flush();

        return $entity;
    }

    /** Names get a random suffix so that they never collide with seeded or other rows. */
    private function persistTeam(string $name, bool $archived = false): Team
    {
        $team = new Team($name.' '.$this->suffix);
        if ($archived) {
            $team->archive();
        }

        return $this->persist($team);
    }

    private function persistType(string $name): TaskType
    {
        return $this->persist(new TaskType($name.' '.$this->suffix));
    }

    private function persistAssociation(Team $team, TaskType $type): TeamTaskType
    {
        return $this->persist(new TeamTaskType($team, $type));
    }

    private function persistTask(Team $team, TaskType $type, Developer $creator, bool $archived = false): Task
    {
        $project = $this->persist(new Project('Project '.bin2hex(random_bytes(6))));
        $task = new Task('A task', $project, $team, $type, $creator);
        if ($archived) {
            $task->archive();
        }

        return $this->persist($task);
    }

    /** No status setter yet: written in the database. */
    private function setTaskStatus(Task $task, string $status): void
    {
        $this->connection()->executeStatement('UPDATE task SET status = ? WHERE id = ?', [$status, $task->getId()]);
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
