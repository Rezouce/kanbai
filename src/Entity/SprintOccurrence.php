<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Domain\Sprint\Exception\SprintAlreadyClosedException;
use App\Domain\Sprint\ExpectedStatus;
use App\Domain\Task\TaskStatus;
use App\Repository\SprintOccurrenceRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One participation of a task in a sprint (a task has a distinct occurrence in each sprint it joins).
 *
 * - Created either as planned at sprint start (planned()) or as added during the sprint
 *   (addedDuringSprint(), "Not planned"); a task appears at most once per sprint.
 * - The start snapshot (status, total story points, type, planned story points, expected status) is
 *   copied at creation and never follows later changes of the task.
 * - The closing data is recorded when the sprint is closed (validation belongs to TASK 052/053); the
 *   comment of a story points modification is a regular App\Entity\Comment associated with the occurrence.
 * - The project, title and assignees (in order, as ids) of the task are frozen by recordClosing()
 *   (TASK 156): empty while the sprint is active, where the current values of the task apply.
 * - Sprints, participating tasks, the type at entry and the project at closing cannot be deleted
 *   while referenced (foreign keys ON DELETE RESTRICT). Developers are never deleted physically
 *   (task assignments reference them with RESTRICT), hence the assignees as a JSON list of ids.
 */
#[ORM\Entity(repositoryClass: SprintOccurrenceRepository::class)]
#[ORM\Table(name: 'sprint_occurrence')]
#[ORM\UniqueConstraint(name: 'uniq_sprint_occurrence_sprint_task', columns: ['sprint_id', 'task_id'])]
class SprintOccurrence
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Sprint::class)]
    #[ORM\JoinColumn(name: 'sprint_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Sprint $sprint;

    #[ORM\ManyToOne(targetEntity: Task::class)]
    #[ORM\JoinColumn(name: 'task_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Task $task;

    #[ORM\Column]
    private bool $addedAfterStart;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $addedAt;

    #[ORM\Column(length: 32, nullable: true, enumType: TaskStatus::class)]
    private ?TaskStatus $statusAtStart;

    #[ORM\Column(nullable: true)]
    private ?float $plannedStoryPoints;

    #[ORM\Column(nullable: true)]
    private ?float $initialTotalStoryPoints;

    #[ORM\Column(length: 32, enumType: ExpectedStatus::class)]
    private ExpectedStatus $expectedStatus;

    #[ORM\ManyToOne(targetEntity: TaskType::class)]
    #[ORM\JoinColumn(name: 'type_at_entry_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private TaskType $typeAtEntry;

    #[ORM\Column(length: 32, nullable: true, enumType: TaskStatus::class)]
    private ?TaskStatus $statusAtEnd = null;

    #[ORM\Column(nullable: true)]
    private ?float $doneStoryPoints = null;

    #[ORM\Column(nullable: true)]
    private ?float $revisedRemainingStoryPoints = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(name: 'project_at_closing_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?Project $projectAtClosing = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $titleAtClosing = null;

    /** @var list<int>|null developer ids in the order of the task assignees, null while the sprint is active */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $assigneeIdsAtClosing = null;

    private function __construct(
        Sprint $sprint,
        Task $task,
        bool $addedAfterStart,
        ?TaskStatus $statusAtStart,
        ?float $plannedStoryPoints,
        ExpectedStatus $expectedStatus,
    ) {
        $this->sprint = $sprint;
        $this->task = $task;
        $this->addedAfterStart = $addedAfterStart;
        $this->addedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->statusAtStart = $statusAtStart;
        $this->plannedStoryPoints = $plannedStoryPoints;
        $this->initialTotalStoryPoints = $task->getStoryPoints();
        $this->expectedStatus = $expectedStatus;
        $this->typeAtEntry = $task->getType();
    }

    /**
     * A task selected when the sprint starts.
     */
    public static function planned(Sprint $sprint, Task $task, ?float $plannedStoryPoints): self
    {
        return new self(
            $sprint,
            $task,
            false,
            $task->getStatus(),
            $plannedStoryPoints,
            ExpectedStatus::forPlanned($plannedStoryPoints, $task->getStoryPoints()),
        );
    }

    /**
     * A task added while the sprint is running ("Not planned"). The status at start is the status
     * effectively entered in the sprint: the caller must have moved a never-sprinted task to To do
     * beforehand (SprintTaskAddition); the others keep their current status.
     */
    public static function addedDuringSprint(Sprint $sprint, Task $task): self
    {
        return new self($sprint, $task, true, $task->getStatus(), null, ExpectedStatus::NotPlanned);
    }

    /**
     * Stores the closing data, with the frozen project, title and assignees of the task; the start snapshot is left untouched. Only while the sprint is
     * active (in the closing transaction): the data of a closed sprint is immutable.
     *
     * @throws SprintAlreadyClosedException when the sprint is closed
     */
    public function recordClosing(TaskStatus $statusAtEnd, float $doneStoryPoints, ?float $revisedRemainingStoryPoints): void
    {
        if (!$this->sprint->isActive()) {
            throw SprintAlreadyClosedException::forSprint($this->sprint->getId());
        }

        $this->statusAtEnd = $statusAtEnd;
        $this->doneStoryPoints = $doneStoryPoints;
        $this->revisedRemainingStoryPoints = $revisedRemainingStoryPoints;
        $this->projectAtClosing = $this->task->getProject();
        $this->titleAtClosing = $this->task->getTitle();
        $this->assigneeIdsAtClosing = array_map(
            static fn (Developer $developer): int => (int) $developer->getId(),
            $this->task->getAssignees(),
        );
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSprint(): Sprint
    {
        return $this->sprint;
    }

    public function getTask(): Task
    {
        return $this->task;
    }

    public function isAddedAfterStart(): bool
    {
        return $this->addedAfterStart;
    }

    public function getAddedAt(): \DateTimeImmutable
    {
        return $this->addedAt;
    }

    public function getStatusAtStart(): ?TaskStatus
    {
        return $this->statusAtStart;
    }

    public function getPlannedStoryPoints(): ?float
    {
        return $this->plannedStoryPoints;
    }

    public function getInitialTotalStoryPoints(): ?float
    {
        return $this->initialTotalStoryPoints;
    }

    public function getExpectedStatus(): ExpectedStatus
    {
        return $this->expectedStatus;
    }

    public function getTypeAtEntry(): TaskType
    {
        return $this->typeAtEntry;
    }

    public function getStatusAtEnd(): ?TaskStatus
    {
        return $this->statusAtEnd;
    }

    public function getDoneStoryPoints(): ?float
    {
        return $this->doneStoryPoints;
    }

    public function getRevisedRemainingStoryPoints(): ?float
    {
        return $this->revisedRemainingStoryPoints;
    }

    public function getProjectAtClosing(): ?Project
    {
        return $this->projectAtClosing;
    }

    public function getTitleAtClosing(): ?string
    {
        return $this->titleAtClosing;
    }

    /**
     * @return list<int>|null null while the sprint is active
     */
    public function getAssigneeIdsAtClosing(): ?array
    {
        return $this->assigneeIdsAtClosing;
    }
}
