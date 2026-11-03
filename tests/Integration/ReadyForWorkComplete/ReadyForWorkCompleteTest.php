<?php

namespace App\Tests\Integration\ReadyForWorkComplete;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Task\ReadyForWork;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 037: complete "Ready for work" computation (App\Service\Task\ReadyForWork).
 * Extends tests/Integration/ReadyForWork/ReadyForWorkTest.php (TASK 023), not duplicated here.
 *
 * Contract:
 * - isReady(Task $task): bool, computed on the fly (no stored flag). True iff the task is
 *   not blocked AND the number of approvals from distinct developers OTHER THAN THE CREATOR
 *   (approvals of deactivated developers included) >= requiredApprovals of the task's
 *   (team, type) association. False when the type is not associated with the task's team.
 *   An approval row of the creator that exists in the database (legacy/raw data,
 *   Task::approve() refuses it) is never counted.
 * - evaluateMany(array $tasks): array<int, bool> -- keyed by task id, one entry per given
 *   task, each value identical to isReady() for that task; [] for []. It must not look the
 *   association up once per task: the number of SQL queries reading `team_task_type` does
 *   not grow with the number of tasks (at most one per distinct team).
 * - requiredApprovalsFor(Task $task): ?int -- requiredApprovals of the task's (team, type)
 *   association, null when not associated.
 */
final class ReadyForWorkCompleteTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private ReadyForWork $readyForWork;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->readyForWork = self::getContainer()->get(ReadyForWork::class);
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ------------------------------------------------------------ isReady()

    public function testARawApprovalRowOfTheCreatorIsNeverCounted(): void
    {
        $alice = $this->register('alice');
        [$team, $type] = $this->persistTeamWithType('Core', 1);
        $task = $this->persistTask($team, $type, $alice);

        $this->insertRawApproval($task, $alice);
        $reloaded = $this->reload($task);
        self::assertSame(1, $reloaded->countApprovals(), 'precondition: the raw creator row is loaded');

        self::assertFalse($this->readyForWork->isReady($reloaded));
    }

    public function testARawApprovalRowOfTheCreatorDoesNotCompleteTheRequiredApprovals(): void
    {
        $alice = $this->register('alice');
        $bob = $this->register('bob');
        [$team, $type, $association] = $this->persistTeamWithType('Core', 2);
        $task = $this->persistTask($team, $type, $alice);
        $task->approve($bob);
        $this->entityManager->flush();

        $this->insertRawApproval($task, $alice);
        $reloaded = $this->reload($task);

        self::assertFalse($this->readyForWork->isReady($reloaded), 'bob + creator row: 1 of 2');

        $association = $this->entityManager->find(TeamTaskType::class, $association->getId());
        $association->changeRequiredApprovals(1);
        $this->entityManager->flush();

        self::assertTrue($this->readyForWork->isReady($reloaded), 'bob: 1 of 1');
    }

    public function testApprovalsOfDistinctDevelopersAreEachCountedOnce(): void
    {
        $alice = $this->register('alice');
        $bob = $this->register('bob');
        $carol = $this->register('carol');
        $dave = $this->register('dave');
        [$team, $type] = $this->persistTeamWithType('Core', 3);
        $task = $this->persistTask($team, $type, $alice);

        $task->approve($bob);
        $task->approve($carol);
        $task->approve($bob);
        $task->approve($carol);
        $this->entityManager->flush();
        self::assertFalse($this->readyForWork->isReady($this->reload($task)), '2 distinct of 3');

        $task = $this->reload($task);
        $task->approve($this->entityManager->find(Developer::class, $dave->getId()));
        $this->entityManager->flush();
        self::assertTrue($this->readyForWork->isReady($this->reload($task)), '3 distinct of 3');
    }

    public function testAnApprovalOfADeactivatedDeveloperCompletesTheRequiredApprovals(): void
    {
        $alice = $this->register('alice');
        $bob = $this->register('bob');
        $carol = $this->register('carol');
        [$team, $type] = $this->persistTeamWithType('Core', 2);
        $task = $this->persistTask($team, $type, $alice);
        $task->approve($bob);
        $task->approve($carol);
        $this->entityManager->flush();

        $bob->deactivate();
        $carol->deactivate();
        $this->entityManager->flush();

        self::assertTrue($this->readyForWork->isReady($this->reload($task)));
    }

    public function testABlockedTaskIsNeverReadyWhateverItsApprovals(): void
    {
        $alice = $this->register('alice');
        $bob = $this->register('bob');
        $carol = $this->register('carol');
        [$team, $type] = $this->persistTeamWithType('Core', 1);
        $task = $this->persistTask($team, $type, $alice);
        $task->approve($bob);
        $task->approve($carol);
        $task->block($bob, 'Waiting for the API contract');
        $this->entityManager->flush();

        self::assertFalse($this->readyForWork->isReady($task));
        self::assertFalse($this->readyForWork->isReady($this->reload($task)), 'reloaded');
    }

    public function testUnblockingReEvaluatesFromTheCurrentApprovals(): void
    {
        $alice = $this->register('alice');
        $bob = $this->register('bob');
        $carol = $this->register('carol');
        [$team, $type] = $this->persistTeamWithType('Core', 2);
        $task = $this->persistTask($team, $type, $alice);
        $task->approve($bob);
        $task->block($bob, 'Waiting for the API contract');
        $this->entityManager->flush();

        // Enough approvals are gathered while the task is blocked.
        $task->approve($carol);
        $this->entityManager->flush();
        self::assertFalse($this->readyForWork->isReady($task), 'blocked with 2 of 2');

        $task->unblock($bob);
        $this->entityManager->flush();
        self::assertTrue($this->readyForWork->isReady($this->reload($task)), 'unblocked with 2 of 2');

        $task = $this->reload($task);
        $task->block($this->entityManager->find(Developer::class, $bob->getId()), 'Again');
        $task->withdrawApproval($this->entityManager->find(Developer::class, $carol->getId()));
        $task->unblock($this->entityManager->find(Developer::class, $bob->getId()));
        $this->entityManager->flush();
        self::assertFalse($this->readyForWork->isReady($this->reload($task)), 'unblocked with 1 of 2');
    }

    public function testTheTagDisappearsAsSoonAsTheConditionsNoLongerHold(): void
    {
        $alice = $this->register('alice');
        $bob = $this->register('bob');
        $carol = $this->register('carol');
        [$team, $type, $association] = $this->persistTeamWithType('Core', 1);
        $task = $this->persistTask($team, $type, $alice);
        $task->approve($bob);
        $this->entityManager->flush();
        self::assertTrue($this->readyForWork->isReady($task), 'initially ready');

        $task->withdrawApproval($bob);
        $this->entityManager->flush();
        self::assertFalse($this->readyForWork->isReady($task), 'approval withdrawn');

        $task->approve($bob);
        $this->entityManager->flush();
        self::assertTrue($this->readyForWork->isReady($task), 'approved again');

        $association->changeRequiredApprovals(2);
        $this->entityManager->flush();
        self::assertFalse($this->readyForWork->isReady($task), 'requirement raised to 2');

        $task->approve($carol);
        $this->entityManager->flush();
        self::assertTrue($this->readyForWork->isReady($task), '2 of 2');

        $task->block($carol, 'Blocked by an incident');
        $this->entityManager->flush();
        self::assertFalse($this->readyForWork->isReady($task), 'blocked');
    }

    public function testARequirementOfZeroMakesANewTaskReadyUnlessItIsBlocked(): void
    {
        $alice = $this->register('alice');
        [$team, $type] = $this->persistTeamWithType('Core', 0);
        $ready = $this->persistTask($team, $type, $alice);
        $blocked = $this->persistTask($team, $type, $alice);
        $blocked->block($alice, 'Blocked from the start');
        $this->entityManager->flush();

        self::assertTrue($this->readyForWork->isReady($this->reload($ready)));
        self::assertFalse($this->readyForWork->isReady($this->reload($blocked)));
    }

    // ------------------------------------------------------------ evaluateMany()

    public function testEvaluateManyOfNoTaskIsEmpty(): void
    {
        self::assertSame([], $this->readyForWork->evaluateMany([]));
    }

    public function testEvaluateManyGivesTheSameResultAsIsReadyForEachTaskKeyedByTaskId(): void
    {
        $alice = $this->register('alice');
        $bob = $this->register('bob');
        $carol = $this->register('carol');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $feature = $this->persistType('Feature');
        $bug = $this->persistType('Bug');
        $chore = $this->persistType('Chore');
        $this->persistAssociation($core, $feature, 1);
        $this->persistAssociation($core, $bug, 0);
        $this->persistAssociation($platform, $feature, 2);
        $this->persistAssociation($platform, $chore, 0);
        // bug is not associated with Platform, chore is not associated with Core.

        $coreFeatureApproved = $this->persistTask($core, $feature, $alice);
        $coreFeatureApproved->approve($bob);
        $coreFeatureNotApproved = $this->persistTask($core, $feature, $alice);
        $coreFeatureCreatorRow = $this->persistTask($core, $feature, $alice);
        $coreBug = $this->persistTask($core, $bug, $alice);
        $coreBugBlocked = $this->persistTask($core, $bug, $alice);
        $coreBugBlocked->block($bob, 'Waiting');
        $coreChoreUnassociated = $this->persistTask($core, $chore, $alice);
        $platformFeatureOneOfTwo = $this->persistTask($platform, $feature, $alice);
        $platformFeatureOneOfTwo->approve($bob);
        $platformFeatureTwoOfTwo = $this->persistTask($platform, $feature, $alice);
        $platformFeatureTwoOfTwo->approve($bob);
        $platformFeatureTwoOfTwo->approve($carol);
        $platformBugUnassociated = $this->persistTask($platform, $bug, $alice);
        $platformChore = $this->persistTask($platform, $chore, $alice);
        $this->entityManager->flush();
        $this->insertRawApproval($coreFeatureCreatorRow, $alice);
        $carol->deactivate();
        $this->entityManager->flush();

        $expected = [
            $coreFeatureApproved->getId() => true,
            $coreFeatureNotApproved->getId() => false,
            $coreFeatureCreatorRow->getId() => false,
            $coreBug->getId() => true,
            $coreBugBlocked->getId() => false,
            $coreChoreUnassociated->getId() => false,
            $platformFeatureOneOfTwo->getId() => false,
            $platformFeatureTwoOfTwo->getId() => true,
            $platformBugUnassociated->getId() => false,
            $platformChore->getId() => true,
        ];
        $tasks = $this->reloadAll(array_keys($expected));

        $result = $this->readyForWork->evaluateMany($tasks);

        $sortedResult = $result;
        ksort($sortedResult);
        $sortedExpected = $expected;
        ksort($sortedExpected);
        self::assertSame($sortedExpected, $sortedResult);

        foreach ($tasks as $task) {
            self::assertSame(
                $this->readyForWork->isReady($task),
                $result[$task->getId()],
                \sprintf('evaluateMany() and isReady() disagree for task %d', $task->getId()),
            );
        }
    }

    public function testEvaluateManyDoesNotLookTheAssociationUpOncePerTask(): void
    {
        $alice = $this->register('alice');
        $bob = $this->register('bob');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $types = [$this->persistType('Feature'), $this->persistType('Bug'), $this->persistType('Chore')];
        foreach ($types as $index => $type) {
            $this->persistAssociation($core, $type, $index);
            $this->persistAssociation($platform, $type, 2 - $index);
        }

        $ids = [];
        for ($i = 0; $i < 10; ++$i) {
            $task = $this->persistTask(0 === $i % 2 ? $core : $platform, $types[$i % 3], $alice);
            if (0 === $i % 4) {
                $task->approve($bob);
            }
            $ids[] = $task->getId();
        }
        $this->entityManager->flush();

        $two = $this->reloadAll([$ids[0], $ids[1]]); // one task of each team
        $twoQueries = $this->countAssociationQueries(fn () => $this->readyForWork->evaluateMany($two));

        $ten = $this->reloadAll($ids);
        $tenQueries = $this->countAssociationQueries(fn () => $this->readyForWork->evaluateMany($ten));

        self::assertLessThanOrEqual(2, $tenQueries, '10 tasks of 2 teams: at most one association query per team');
        self::assertLessThanOrEqual($twoQueries, $tenQueries, 'the number of association queries does not grow with the number of tasks');
    }

    // ------------------------------------------------------------ requiredApprovalsFor()

    public function testRequiredApprovalsForGivesTheRuleOfTheTasksOwnTeamAndType(): void
    {
        $alice = $this->register('alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $feature = $this->persistType('Feature');
        $bug = $this->persistType('Bug');
        $coreFeature = $this->persistAssociation($core, $feature, 2);
        $this->persistAssociation($core, $bug, 0);
        $this->persistAssociation($platform, $feature, 5);

        $featureTask = $this->persistTask($core, $feature, $alice);
        $bugTask = $this->persistTask($core, $bug, $alice);

        self::assertSame(2, $this->readyForWork->requiredApprovalsFor($featureTask));
        self::assertSame(0, $this->readyForWork->requiredApprovalsFor($bugTask));

        $coreFeature->changeRequiredApprovals(3);
        $this->entityManager->flush();
        self::assertSame(3, $this->readyForWork->requiredApprovalsFor($this->reload($featureTask)), 'rule change applies immediately');
    }

    public function testRequiredApprovalsForIsNullWhenTheTypeIsNotAssociatedWithTheTeam(): void
    {
        $alice = $this->register('alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        $type = $this->persistType('Unassociated');
        $this->persistAssociation($platform, $type, 1);

        $task = $this->persistTask($core, $type, $alice);

        self::assertNull($this->readyForWork->requiredApprovalsFor($task));
    }

    // ---------------------------------------------------------------- helpers

    private function countAssociationQueries(callable $call): int
    {
        $container = self::getContainer();
        self::assertTrue(
            $container->has('doctrine.debug_data_holder'),
            'doctrine.debug_data_holder (Doctrine debug middleware, enabled with kernel.debug) is needed to count queries',
        );
        /** @var DebugDataHolder $holder */
        $holder = $container->get('doctrine.debug_data_holder');
        $holder->reset();

        $call();

        $count = 0;
        foreach ($holder->getData() as $queries) {
            foreach ($queries as $query) {
                if (str_contains(strtolower($query['sql']), 'team_task_type')) {
                    ++$count;
                }
            }
        }

        return $count;
    }

    /** Inserts an approval row bypassing Task::approve() (legacy/raw data). */
    private function insertRawApproval(Task $task, Developer $developer): void
    {
        $this->entityManager->getConnection()->insert('approval', [
            'task_id' => $task->getId(),
            'developer_id' => $developer->getId(),
            'approved_at' => '2020-01-01 00:00:00.000000+00',
        ]);
    }

    private function reload(Task $task): Task
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    /**
     * @param list<int> $ids
     *
     * @return list<Task>
     */
    private function reloadAll(array $ids): array
    {
        $this->entityManager->clear();
        $tasks = [];
        foreach ($ids as $id) {
            $task = $this->entityManager->find(Task::class, $id);
            self::assertNotNull($task);
            $tasks[] = $task;
        }

        return $tasks;
    }

    private function register(string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($name.'.'.$this->suffix.'@example.com', ucfirst($name), 'S3cret-password!');
    }

    /**
     * @return array{Team, TaskType, TeamTaskType}
     */
    private function persistTeamWithType(string $teamName, int $requiredApprovals): array
    {
        $team = $this->persistTeam($teamName);
        $type = $this->persistType('Feature');

        return [$team, $type, $this->persistAssociation($team, $type, $requiredApprovals)];
    }

    private function persistTeam(string $name): Team
    {
        $team = new Team($name.' '.$this->suffix);
        $this->entityManager->persist($team);
        $this->entityManager->flush();

        return $team;
    }

    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name.' '.$this->suffix);
        $this->entityManager->persist($type);
        $this->entityManager->flush();

        return $type;
    }

    private function persistAssociation(Team $team, TaskType $type, int $requiredApprovals): TeamTaskType
    {
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $this->entityManager->persist($association);
        $this->entityManager->flush();

        return $association;
    }

    private function persistTask(Team $team, TaskType $type, Developer $creator): Task
    {
        $project = new Project('Project RFW037 '.bin2hex(random_bytes(6)));
        $task = new Task('A task', $project, $team, $type, $creator);
        $this->entityManager->persist($project);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }
}
