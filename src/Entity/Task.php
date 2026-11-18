<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Domain\Task\Exception\BlockCommentRequiredException;
use App\Domain\Task\Exception\CreatorCannotApproveException;
use App\Domain\Task\Exception\InvalidStoryPointsException;
use App\Domain\Task\Exception\TaskAlreadyBlockedException;
use App\Domain\Task\Exception\TaskNotBlockedException;
use App\Domain\Task\StoryPoints;
use App\Domain\Task\TaskStatus;
use App\Repository\TaskRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A task: belongs to exactly one project, one team and one type, created by a developer.
 *
 * - Description and DoD are rich text stored as TipTap/ProseMirror JSON documents
 *   (see docs/architecture.md, "Rich text format"); null means empty.
 * - Story points are optional, any finite number >= 0 kept as given (App\Domain\Task\StoryPoints).
 * - The initial status is "To do"; status transitions and blocking are business rules
 *   handled by later use cases, hence no setters here.
 * - Assignees are ordered by assignment date; a developer is assigned at most once.
 * - Approvers are ordered by approval date; a developer approves at most once and the
 *   creator never approves. Approvals are independent of assignments and comments.
 * - Blocking keeps a history of blockage cycles (see Blockage), ordered by blocking date; at most
 *   one is active and the "blocked" column mirrors it. Blocking never changes the status.
 * - Archiving keeps the task and its content, with the date, author and comment of the first
 *   archiving; it is definitive (no restore).
 * - The type changes only through reassignType(), called by services that enforce the
 *   team associations.
 * - The referenced project, team, type and creator cannot be deleted while the task
 *   exists (foreign keys ON DELETE RESTRICT).
 */
#[ORM\Entity(repositoryClass: TaskRepository::class)]
#[ORM\Table(name: 'task')]
#[ORM\HasLifecycleCallbacks]
class Task
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Optimistic version (TASK 136): incremented by Doctrine at every update of the task row. */
    #[ORM\Version]
    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $version = 1;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 255)]
    private string $title;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $description = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $dod = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(name: 'project_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\ManyToOne(targetEntity: Team::class)]
    #[ORM\JoinColumn(name: 'team_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Team $team;

    #[ORM\ManyToOne(targetEntity: TaskType::class)]
    #[ORM\JoinColumn(name: 'type_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private TaskType $type;

    #[ORM\Column(nullable: true)]
    private ?float $storyPoints = null;

    #[ORM\Column(length: 32, enumType: TaskStatus::class, options: ['default' => 'todo'])]
    private TaskStatus $status = TaskStatus::ToDo;

    #[ORM\Column]
    private int $backlogPosition = 0;

    #[ORM\Column(options: ['default' => false])]
    private bool $blocked = false;

    #[ORM\ManyToOne(targetEntity: Developer::class)]
    #[ORM\JoinColumn(name: 'creator_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Developer $creator;

    /** @var Collection<int, TaskAssignment> */
    #[ORM\OneToMany(targetEntity: TaskAssignment::class, mappedBy: 'task', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['assignedAt' => 'ASC', 'id' => 'ASC'])]
    private Collection $assignments;

    /** @var Collection<int, Approval> */
    #[ORM\OneToMany(targetEntity: Approval::class, mappedBy: 'task', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['approvedAt' => 'ASC', 'id' => 'ASC'])]
    private Collection $approvals;

    /** @var Collection<int, Blockage> */
    #[ORM\OneToMany(targetEntity: Blockage::class, mappedBy: 'task', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['blockedAt' => 'ASC', 'id' => 'ASC'])]
    private Collection $blockages;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $updatedAt;

    private bool $keepUpdatedAt = false;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME, nullable: true)]
    private ?\DateTimeImmutable $archivedAt = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $archiveComment = null;

    #[ORM\ManyToOne(targetEntity: Developer::class)]
    #[ORM\JoinColumn(name: 'archived_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?Developer $archivedBy = null;

    public function __construct(string $title, Project $project, Team $team, TaskType $type, Developer $creator)
    {
        $this->title = $title;
        $this->project = $project;
        $this->team = $team;
        $this->type = $type;
        $this->creator = $creator;
        $this->assignments = new ArrayCollection();
        $this->approvals = new ArrayCollection();
        $this->blockages = new ArrayCollection();
        $this->createdAt = self::now();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    /**
     * @return array<string, mixed>|null TipTap/ProseMirror JSON document
     */
    public function getDescription(): ?array
    {
        return $this->description;
    }

    /**
     * @param array<string, mixed>|null $description TipTap/ProseMirror JSON document, null to clear
     */
    public function setDescription(?array $description): void
    {
        $this->description = $description;
    }

    /**
     * @return array<string, mixed>|null TipTap/ProseMirror JSON document
     */
    public function getDod(): ?array
    {
        return $this->dod;
    }

    /**
     * @param array<string, mixed>|null $dod TipTap/ProseMirror JSON document, null to clear
     */
    public function setDod(?array $dod): void
    {
        $this->dod = $dod;
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    /**
     * Moves the task to another project (no-op when unchanged). Approvals, team, type and
     * sprint history are untouched. Business rules (the project must be active) belong to the
     * calling service, App\Service\Task\TaskEditing.
     */
    public function moveToProject(Project $project): void
    {
        $this->project = $project;
    }

    public function getTeam(): Team
    {
        return $this->team;
    }

    public function getType(): TaskType
    {
        return $this->type;
    }

    /**
     * Moves the task to another type (no-op when unchanged). Status, approvals and sprint
     * history (SprintOccurrence::typeAtEntry) are untouched. Business rules (the type must be
     * associated with the team, under the team lock) belong to the calling service, e.g.
     * App\Service\TaskType\TeamTaskTypeAssociation::dissociate().
     */
    public function reassignType(TaskType $type): void
    {
        $this->type = $type;
    }

    /**
     * Moves the task to another team at the given backlog position. Project, type, approvals,
     * assignees and sprint history are untouched (a type change is a separate
     * reassignType()). Business rules (backlog task, active target team, type associated with
     * it, top position, under the team locks) belong to App\Service\Task\TaskTeamChange.
     */
    public function moveToTeam(Team $team, int $backlogPosition): void
    {
        $this->team = $team;
        $this->backlogPosition = $backlogPosition;
    }

    public function getCreator(): Developer
    {
        return $this->creator;
    }

    public function getStoryPoints(): ?float
    {
        return $this->storyPoints;
    }

    /**
     * @throws InvalidStoryPointsException negative or not finite (the current value is kept)
     */
    public function setStoryPoints(?float $storyPoints): void
    {
        StoryPoints::assertValid($storyPoints);
        $this->storyPoints = $storyPoints;
    }

    public function getStatus(): TaskStatus
    {
        return $this->status;
    }

    /**
     * Moves the task to the given status (no-op when unchanged). Business rules (blocked task,
     * allowed transitions, reopening Done only in an active sprint) belong to the calling
     * service, App\Service\Task\TaskStatusTransition. Blocking and assignees are untouched.
     */
    public function moveToStatus(TaskStatus $status): void
    {
        $this->status = $status;
    }

    public function getBacklogPosition(): int
    {
        return $this->backlogPosition;
    }

    public function setBacklogPosition(int $backlogPosition): void
    {
        $this->backlogPosition = $backlogPosition;
    }

    public function isBlocked(): bool
    {
        return $this->blocked;
    }

    /**
     * Blocks the task, opening a new blockage cycle. The status is unchanged.
     *
     * @throws BlockCommentRequiredException when the comment is blank
     * @throws TaskAlreadyBlockedException   when the task is already blocked
     */
    public function block(Developer $developer, string $comment): Blockage
    {
        if ('' === trim($comment)) {
            throw BlockCommentRequiredException::forTask($this->id);
        }

        if (null !== $this->getCurrentBlockage()) {
            throw TaskAlreadyBlockedException::forTask($this->id);
        }

        $blockedAt = self::now();
        $last = $this->blockages->last();
        if (false !== $last) {
            // Keep the history strictly increasing even within the same microsecond:
            // a new cycle starts after the previous one ended.
            $previous = $last->getUnblockedAt() ?? $last->getBlockedAt();
            if ($blockedAt <= $previous) {
                $blockedAt = $previous->modify('+1 microsecond');
            }
        }

        $blockage = new Blockage($this, $developer, $comment, $blockedAt);
        $this->blockages->add($blockage);
        $this->blocked = true;

        return $blockage;
    }

    /**
     * Unblocks the task, closing the current blockage (kept in the history). The status is unchanged.
     *
     * @throws TaskNotBlockedException when the task is not blocked
     */
    public function unblock(Developer $developer): Blockage
    {
        $blockage = $this->getCurrentBlockage();
        if (null === $blockage) {
            throw TaskNotBlockedException::forTask($this->id);
        }

        $unblockedAt = self::now();
        if ($unblockedAt <= $blockage->getBlockedAt()) {
            // The unblocking is strictly after the blocking, even within the same microsecond.
            $unblockedAt = $blockage->getBlockedAt()->modify('+1 microsecond');
        }

        $blockage->close($developer, $unblockedAt);
        $this->blocked = false;

        return $blockage;
    }

    /**
     * The active blockage, if any (at most one, the latest cycle).
     */
    public function getCurrentBlockage(): ?Blockage
    {
        $last = $this->blockages->last();

        return false !== $last && $last->isActive() ? $last : null;
    }

    /**
     * All blockage cycles, in chronological order (the current one last).
     *
     * @return list<Blockage>
     */
    public function getBlockages(): array
    {
        return array_values($this->blockages->toArray());
    }

    /**
     * Developers assigned to the task, in assignment order.
     *
     * @return list<Developer>
     */
    public function getAssignees(): array
    {
        return array_values($this->assignments->map(
            static fn (TaskAssignment $assignment): Developer => $assignment->getDeveloper(),
        )->toArray());
    }

    public function isAssignedTo(Developer $developer): bool
    {
        return null !== $this->findAssignment($developer);
    }

    /**
     * Idempotent: assigning an already assigned developer keeps the original assignment.
     */
    public function assign(Developer $developer): void
    {
        if ($this->isAssignedTo($developer)) {
            return;
        }

        $assignedAt = self::now();
        $last = $this->assignments->last();
        if (false !== $last && $assignedAt <= $last->getAssignedAt()) {
            // Keep the stored order strictly increasing even within the same microsecond.
            $assignedAt = $last->getAssignedAt()->modify('+1 microsecond');
        }

        $this->assignments->add(new TaskAssignment($this, $developer, $assignedAt));
    }

    /**
     * Replaces $replaced by $developer, who takes his position (same assignedAt; the other
     * assignees keep their order). No-op when $replaced is not assigned or $developer already is.
     * The in-memory collection is not re-sorted: callers refresh the task after the flush.
     */
    public function replaceAssignee(Developer $replaced, Developer $developer): void
    {
        $assignment = $this->findAssignment($replaced);
        if (null === $assignment || $this->isAssignedTo($developer)) {
            return;
        }

        $this->assignments->removeElement($assignment);
        $this->assignments->add(new TaskAssignment($this, $developer, $assignment->getAssignedAt()));
    }

    /**
     * No-op when the developer is not assigned.
     */
    public function unassign(Developer $developer): void
    {
        $assignment = $this->findAssignment($developer);
        if (null !== $assignment) {
            $this->assignments->removeElement($assignment);
        }
    }

    /**
     * Developers who approved the task, in approval order.
     *
     * @return list<Developer>
     */
    public function getApprovers(): array
    {
        return array_values($this->approvals->map(
            static fn (Approval $approval): Developer => $approval->getDeveloper(),
        )->toArray());
    }

    public function countApprovals(): int
    {
        return $this->approvals->count();
    }

    public function hasApprovalFrom(Developer $developer): bool
    {
        return null !== $this->findApproval($developer);
    }

    /**
     * Idempotent: approving again keeps the original approval.
     *
     * @throws CreatorCannotApproveException when the developer is the task creator
     */
    public function approve(Developer $developer): void
    {
        if ($developer === $this->creator) {
            throw CreatorCannotApproveException::forTask($this->id);
        }

        if ($this->hasApprovalFrom($developer)) {
            return;
        }

        $approvedAt = self::now();
        $last = $this->approvals->last();
        if (false !== $last && $approvedAt <= $last->getApprovedAt()) {
            // Keep the stored order strictly increasing even within the same microsecond.
            $approvedAt = $last->getApprovedAt()->modify('+1 microsecond');
        }

        $this->approvals->add(new Approval($this, $developer, $approvedAt));
    }

    /**
     * Withdraws the developer's own approval; no-op when they have not approved.
     */
    public function withdrawApproval(Developer $developer): void
    {
        $approval = $this->findApproval($developer);
        if (null !== $approval) {
            $this->approvals->removeElement($approval);
        }
    }

    /**
     * Removes every approval (orphan removal deletes the rows at the next flush). Business
     * rule (when the approvals must be reset): App\Service\Task\ApprovalReset.
     */
    public function resetApprovals(): void
    {
        $this->approvals->clear();
    }

    public function isArchived(): bool
    {
        return null !== $this->archivedAt;
    }

    public function getArchivedAt(): ?\DateTimeImmutable
    {
        return $this->archivedAt;
    }

    /**
     * Deletion comment given when the task was archived (TASK 034), null when not archived (or
     * archived without one).
     */
    public function getArchiveComment(): ?string
    {
        return $this->archiveComment;
    }

    /**
     * Developer who archived the task (TASK 034), null when not archived (or archived without
     * an author).
     */
    public function getArchivedBy(): ?Developer
    {
        return $this->archivedBy;
    }

    /**
     * Archiving an already archived task is a no-op: the first archiving (date, author,
     * comment) is kept, an archived task is never restored. Business rules (when a task is
     * archived instead of deleted, mandatory comment): App\Service\Task\TaskDeletion.
     */
    public function archive(?Developer $by = null, ?string $comment = null): void
    {
        if ($this->isArchived()) {
            return;
        }

        $this->archivedAt = self::now();
        $this->archivedBy = $by;
        $this->archiveComment = $comment;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Replaces the rich-text documents without refreshing updatedAt: used when the file references
     * of a just-created task are rewritten (the content is not edited, TASK 105).
     *
     * @param array<string, mixed>|null $description
     * @param array<string, mixed>|null $dod
     */
    public function rewriteFileReferences(?array $description, ?array $dod): void
    {
        if ($description === $this->description && $dod === $this->dod) {
            return;
        }
        $this->description = $description;
        $this->dod = $dod;
        $this->keepUpdatedAt = true;
    }

    #[ORM\PreUpdate]
    public function refreshOnUpdate(): void
    {
        if ($this->keepUpdatedAt) {
            $this->keepUpdatedAt = false;

            return;
        }
        $this->touch();
    }

    public function touch(): void
    {
        $this->updatedAt = self::now();
    }

    private function findAssignment(Developer $developer): ?TaskAssignment
    {
        foreach ($this->assignments as $assignment) {
            if ($assignment->getDeveloper() === $developer) {
                return $assignment;
            }
        }

        return null;
    }

    private function findApproval(Developer $developer): ?Approval
    {
        foreach ($this->approvals as $approval) {
            if ($approval->getDeveloper() === $developer) {
                return $approval;
            }
        }

        return null;
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
