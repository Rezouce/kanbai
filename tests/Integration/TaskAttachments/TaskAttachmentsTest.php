<?php

namespace App\Tests\Integration\TaskAttachments;

use App\Domain\Attachment\AttachmentContext;
use App\Domain\Attachment\Exception\AnonymizationNotConfirmedException;
use App\Domain\Attachment\Exception\CommentAttachmentNotEditableException;
use App\Domain\Attachment\Exception\InvalidAttachmentContextException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Attachment\TaskAttachments;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 029: attachments added directly to a task (App\Service\Attachment\TaskAttachments).
 *
 * Contract:
 * - add(Task $task, Developer $uploadedBy, AttachmentContext $context, \SplFileInfo $file,
 *   string $originalName, bool $anonymized): Attachment -- stores the file (through
 *   AttachmentStorage) with the given context (Task, Description or Dod) and returns the
 *   persisted attachment. The stored bytes are exactly the uploaded ones (no automatic
 *   anonymization), any format. Never touches the approvals.
 *   - $anonymized false: App\Domain\Attachment\Exception\AnonymizationNotConfirmedException,
 *     nothing stored (no row, no file).
 *   - context Comment: App\Domain\Attachment\Exception\InvalidAttachmentContextException
 *     (comment attachments are added through comments, TASK 030), nothing stored.
 * - delete(Attachment $attachment, Developer $actor): void -- removes the row, then the file
 *   once the flush succeeded; then App\Service\Task\ApprovalReset::afterContentChange().
 * - replace(Attachment $attachment, Developer $actor, \SplFileInfo $file, string $originalName,
 *   bool $anonymized): Attachment -- a NEW attachment (new id, same task and context, uploaded
 *   by $actor) replaces the old one, whose row and file are removed; then
 *   ApprovalReset::afterContentChange(). $anonymized false: AnonymizationNotConfirmedException,
 *   nothing changed.
 * - delete()/replace() of a comment attachment (context Comment):
 *   App\Domain\Attachment\Exception\CommentAttachmentNotEditableException, nothing changed.
 * - Approval reset: deleting or replacing removes ALL the approvals of the task iff it is
 *   Ready for work (ReadyForWork::isReady) AND in the backlog (no SprintOccurrence in an
 *   active sprint). Otherwise approvals are kept.
 * - TASK 087, active sprint lock: add(), delete() and replace() of a task taking part in an
 *   active sprint (SprintOccurrenceRepository::isInActiveSprint) throw
 *   App\Domain\Task\Exception\TaskLockedInActiveSprintException, nothing changed (no row, no
 *   file, approvals kept). A task back in the backlog after a closed sprint is not locked.
 *   Comment attachments (TASK 030) are not concerned.
 *
 * Fetched with static::getContainer()->get(TaskAttachments::class): it must stay available in
 * the test container (public `test.` alias under when@test in config/services.yaml).
 */
final class TaskAttachmentsTest extends KernelTestCase
{
    use TestStorageDirectoryTrait;

    private EntityManagerInterface $entityManager;
    private TaskAttachments $attachments;
    private AttachmentStorage $storage;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;
    private Developer $carol;
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->attachments = self::getContainer()->get(TaskAttachments::class);
        $this->storage = self::getContainer()->get(AttachmentStorage::class);
        $this->suffix = bin2hex(random_bytes(4));

        $this->alice = $this->newDeveloper('alice@example.com', 'Alice');
        $this->bob = $this->newDeveloper('bob@example.com', 'Bob');
        $this->carol = $this->newDeveloper('carol@example.com', 'Carol');
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- add

    /**
     * @return iterable<string, array{AttachmentContext}>
     */
    public static function directContexts(): iterable
    {
        yield 'task' => [AttachmentContext::Task];
        yield 'description' => [AttachmentContext::Description];
        yield 'dod' => [AttachmentContext::Dod];
    }

    #[DataProvider('directContexts')]
    public function testAddStoresTheFileWithItsContext(AttachmentContext $context): void
    {
        $task = $this->newTask(requiredApprovals: 1);

        $attachment = $this->attachments->add($task, $this->bob, $context, $this->file('Hello Kanbai'), 'notes.txt', true);

        self::assertIsInt($attachment->getId());
        self::assertSame($context, $attachment->getContext());
        self::assertSame('Hello Kanbai', $this->storage->read($attachment));

        $reloaded = $this->reload($attachment);
        self::assertSame($task->getId(), $reloaded->getTask()->getId());
        self::assertSame($this->bob->getId(), $reloaded->getUploadedBy()->getId());
        self::assertSame($context, $reloaded->getContext());
        self::assertNull($reloaded->getComment());
        self::assertSame('notes.txt', $reloaded->getOriginalName());
        self::assertSame(12, $reloaded->getSize());
    }

    public function testStoredBytesAreExactlyTheUploadedOnes(): void
    {
        $task = $this->newTask(requiredApprovals: 1);
        $content = "Name: Jane Doe\x00\x01\xff binary \r\n tail";

        $attachment = $this->attachments->add($task, $this->bob, AttachmentContext::Task, $this->file($content), 'dump.bin', true);

        self::assertSame($content, $this->storage->read($attachment));
        self::assertSame(\strlen($content), $attachment->getSize());
    }

    public function testAddingIsRefusedWhenAnonymizationIsNotConfirmed(): void
    {
        $task = $this->newTask(requiredApprovals: 1);

        try {
            $this->attachments->add($task, $this->bob, AttachmentContext::Task, $this->file('secret'), 'secret.txt', false);
            self::fail('AnonymizationNotConfirmedException expected.');
        } catch (AnonymizationNotConfirmedException) {
        }

        self::assertSame(0, $this->countAttachments($task));
        self::assertSame([], $this->storedFiles());
    }

    public function testCommentContextIsRefused(): void
    {
        $task = $this->newTask(requiredApprovals: 1);

        try {
            $this->attachments->add($task, $this->bob, AttachmentContext::Comment, $this->file('x'), 'x.txt', true);
            self::fail('InvalidAttachmentContextException expected.');
        } catch (InvalidAttachmentContextException) {
        }

        self::assertSame(0, $this->countAttachments($task));
        self::assertSame([], $this->storedFiles());
    }

    #[DataProvider('directContexts')]
    public function testAddingIsRefusedForATaskInAnActiveSprint(AttachmentContext $context): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        $this->putInSprint($task, active: true);

        try {
            $this->attachments->add($task, $this->bob, $context, $this->file('x'), 'x.txt', true);
            self::fail('TaskLockedInActiveSprintException expected.');
        } catch (TaskLockedInActiveSprintException) {
        }

        self::assertSame(0, $this->countAttachments($task));
        self::assertSame([], $this->storedFiles());
        self::assertSame(1, $this->countApprovals($task));
    }

    public function testAddingIsAllowedForATaskBackInTheBacklogAfterAClosedSprint(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        $this->putInSprint($task, active: false);

        $attachment = $this->attachments->add($task, $this->carol, AttachmentContext::Task, $this->file('x'), 'x.txt', true);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertIsInt($attachment->getId());
        self::assertSame(1, $this->countAttachments($task));
        self::assertSame(1, $this->countApprovals($task), 'Adding never resets the approvals.');
    }

    public function testAddingKeepsTheApprovalsOfAReadyTaskInTheBacklog(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);

        $this->attachments->add($task, $this->carol, AttachmentContext::Task, $this->file('x'), 'x.txt', true);
        $this->attachments->add($task, $this->carol, AttachmentContext::Description, $this->file('y'), 'y.txt', true);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(1, $this->countApprovals($task));
    }

    // ---------------------------------------------------------------- delete

    public function testDeleteRemovesTheRowAndTheFile(): void
    {
        $task = $this->newTask(requiredApprovals: 1);
        $attachment = $this->attachments->add($task, $this->bob, AttachmentContext::Dod, $this->file('gone'), 'gone.txt', true);
        $kept = $this->attachments->add($task, $this->bob, AttachmentContext::Task, $this->file('kept'), 'kept.txt', true);
        $id = $attachment->getId();
        $path = $this->storage->path($attachment);
        self::assertFileExists($path);

        $this->attachments->delete($attachment, $this->carol);
        $this->entityManager->clear();

        self::assertNull($this->entityManager->find(Attachment::class, $id));
        self::assertFileDoesNotExist($path);
        $keptReloaded = $this->entityManager->find(Attachment::class, $kept->getId());
        self::assertNotNull($keptReloaded);
        self::assertSame('kept', $this->storage->read($keptReloaded));
    }

    public function testDeletingACommentAttachmentIsRefused(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        $attachment = $this->commentAttachment($task);
        $path = $this->storage->path($attachment);

        try {
            $this->attachments->delete($attachment, $this->alice);
            self::fail('CommentAttachmentNotEditableException expected.');
        } catch (CommentAttachmentNotEditableException) {
        }

        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->find(Attachment::class, $attachment->getId()));
        self::assertFileExists($path);
        self::assertSame(1, $this->countApprovals($task));
    }

    public function testDeletingResetsTheApprovalsOfAReadyTaskInTheBacklog(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob, $this->carol]);
        $attachment = $this->attachments->add($task, $this->bob, AttachmentContext::Task, $this->file('x'), 'x.txt', true);

        $this->attachments->delete($attachment, $this->bob);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(0, $this->countApprovals($task));
    }

    public function testDeletingKeepsTheApprovalsOfATaskThatIsNotReady(): void
    {
        $task = $this->newTask(requiredApprovals: 3, approvers: [$this->bob, $this->carol]);
        $attachment = $this->attachments->add($task, $this->bob, AttachmentContext::Description, $this->file('x'), 'x.txt', true);

        $this->attachments->delete($attachment, $this->bob);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(2, $this->countApprovals($task));
    }

    public function testDeletingIsRefusedForATaskInAnActiveSprint(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        $attachment = $this->attachments->add($task, $this->bob, AttachmentContext::Task, $this->file('x'), 'x.txt', true);
        $path = $this->storage->path($attachment);
        $this->putInSprint($task, active: true);

        try {
            $this->attachments->delete($attachment, $this->bob);
            self::fail('TaskLockedInActiveSprintException expected.');
        } catch (TaskLockedInActiveSprintException) {
        }

        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->find(Attachment::class, $attachment->getId()));
        self::assertFileExists($path);
        self::assertSame(1, $this->countApprovals($task));
    }

    public function testDeletingResetsTheApprovalsOfAReadyTaskBackInTheBacklogAfterAClosedSprint(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        $this->putInSprint($task, active: false);
        $attachment = $this->attachments->add($task, $this->bob, AttachmentContext::Dod, $this->file('x'), 'x.txt', true);

        $this->attachments->delete($attachment, $this->bob);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(0, $this->countApprovals($task));
    }

    // ---------------------------------------------------------------- replace

    public function testReplaceCreatesANewAttachmentAndRemovesTheOldOne(): void
    {
        $task = $this->newTask(requiredApprovals: 1);
        $old = $this->attachments->add($task, $this->bob, AttachmentContext::Description, $this->file('version 1'), 'v1.txt', true);
        $oldId = $old->getId();
        $oldPath = $this->storage->path($old);

        $new = $this->attachments->replace($old, $this->carol, $this->file('version 2!'), 'v2.txt', true);

        self::assertIsInt($new->getId());
        self::assertNotSame($oldId, $new->getId());
        self::assertSame('version 2!', $this->storage->read($new));

        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Attachment::class, $oldId));
        self::assertFileDoesNotExist($oldPath);
        $reloaded = $this->entityManager->find(Attachment::class, $new->getId());
        self::assertNotNull($reloaded);
        self::assertSame($task->getId(), $reloaded->getTask()->getId());
        self::assertSame(AttachmentContext::Description, $reloaded->getContext());
        self::assertSame($this->carol->getId(), $reloaded->getUploadedBy()->getId());
        self::assertSame('v2.txt', $reloaded->getOriginalName());
        self::assertSame(10, $reloaded->getSize());
        self::assertSame(1, $this->countAttachments($task));
    }

    public function testReplacingIsRefusedWhenAnonymizationIsNotConfirmed(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        $old = $this->attachments->add($task, $this->bob, AttachmentContext::Task, $this->file('version 1'), 'v1.txt', true);
        $path = $this->storage->path($old);

        try {
            $this->attachments->replace($old, $this->carol, $this->file('version 2'), 'v2.txt', false);
            self::fail('AnonymizationNotConfirmedException expected.');
        } catch (AnonymizationNotConfirmedException) {
        }

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Attachment::class, $old->getId());
        self::assertNotNull($reloaded);
        self::assertSame('version 1', $this->storage->read($reloaded));
        self::assertFileExists($path);
        self::assertSame(1, $this->countAttachments($task));
        self::assertCount(1, $this->storedFiles());
        self::assertSame(1, $this->countApprovals($task));
    }

    public function testReplacingACommentAttachmentIsRefused(): void
    {
        $task = $this->newTask(requiredApprovals: 1);
        $attachment = $this->commentAttachment($task);

        try {
            $this->attachments->replace($attachment, $this->alice, $this->file('other'), 'other.txt', true);
            self::fail('CommentAttachmentNotEditableException expected.');
        } catch (CommentAttachmentNotEditableException) {
        }

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Attachment::class, $attachment->getId());
        self::assertNotNull($reloaded);
        self::assertSame('comment file', $this->storage->read($reloaded));
        self::assertSame(1, $this->countAttachments($task));
    }

    public function testReplacingResetsTheApprovalsOfAReadyTaskInTheBacklog(): void
    {
        $task = $this->newTask(requiredApprovals: 2, approvers: [$this->bob, $this->carol]);
        $old = $this->attachments->add($task, $this->bob, AttachmentContext::Task, $this->file('v1'), 'v1.txt', true);

        $this->attachments->replace($old, $this->bob, $this->file('v2'), 'v2.txt', true);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(0, $this->countApprovals($task));
    }

    public function testReplacingIsRefusedForATaskInAnActiveSprint(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        $old = $this->attachments->add($task, $this->bob, AttachmentContext::Task, $this->file('v1'), 'v1.txt', true);
        $path = $this->storage->path($old);
        $this->putInSprint($task, active: true);

        try {
            $this->attachments->replace($old, $this->bob, $this->file('v2'), 'v2.txt', true);
            self::fail('TaskLockedInActiveSprintException expected.');
        } catch (TaskLockedInActiveSprintException) {
        }

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Attachment::class, $old->getId());
        self::assertNotNull($reloaded);
        self::assertSame('v1', $this->storage->read($reloaded));
        self::assertFileExists($path);
        self::assertSame(1, $this->countAttachments($task));
        self::assertCount(1, $this->storedFiles());
        self::assertSame(1, $this->countApprovals($task));
    }

    public function testReplacingResetsTheApprovalsOfAReadyTaskBackInTheBacklogAfterAClosedSprint(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        $this->putInSprint($task, active: false);
        $old = $this->attachments->add($task, $this->bob, AttachmentContext::Task, $this->file('v1'), 'v1.txt', true);

        $this->attachments->replace($old, $this->bob, $this->file('v2'), 'v2.txt', true);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(0, $this->countApprovals($task));
    }

    public function testReplacingKeepsTheApprovalsOfABlockedTask(): void
    {
        $task = $this->newTask(requiredApprovals: 1, approvers: [$this->bob]);
        $task->block($this->carol, 'Waiting for the customer');
        $this->entityManager->flush();
        $old = $this->attachments->add($task, $this->bob, AttachmentContext::Task, $this->file('v1'), 'v1.txt', true);

        $this->attachments->replace($old, $this->bob, $this->file('v2'), 'v2.txt', true);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(1, $this->countApprovals($task));
    }

    // ---------------------------------------------------------------- helpers

    private function newDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    /**
     * A task created by Alice, whose type is associated with its team with the given rule.
     *
     * @param list<Developer> $approvers
     */
    private function newTask(int $requiredApprovals, array $approvers = []): Task
    {
        $project = new Project('Task 029 project '.$this->suffix);
        $team = new Team('Task 029 team '.$this->suffix);
        $type = new TaskType('Task 029 type '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $task = new Task('Fix the login page', $project, $team, $type, $this->alice);
        foreach ([$project, $team, $type, $association, $task] as $entity) {
            $this->entityManager->persist($entity);
        }
        foreach ($approvers as $approver) {
            $task->approve($approver);
        }
        $this->entityManager->flush();

        return $task;
    }

    private function putInSprint(Task $task, bool $active): void
    {
        $sprint = new Sprint($task->getTeam(), 1, 'Sprint 1 - '.$this->suffix);
        $this->entityManager->persist($sprint);
        $this->entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
        $this->entityManager->flush();
        if (!$active) {
            $sprint->close();
            $this->entityManager->flush();
        }
    }

    private function commentAttachment(Task $task): Attachment
    {
        $comment = new Comment($task, $this->bob, ['type' => 'doc', 'content' => []]);
        $this->entityManager->persist($comment);
        $this->entityManager->flush();

        return $this->storage->storeForComment($comment, $this->bob, 'comment.txt', 'comment file');
    }

    private function file(string $content): \SplFileInfo
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-029-');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return new \SplFileInfo($path);
    }

    private function reload(Attachment $attachment): Attachment
    {
        $id = $attachment->getId();
        self::assertIsInt($id);
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Attachment::class, $id);
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function countAttachments(Task $task): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM attachment WHERE task_id = ?', [$task->getId()]);
    }

    private function countApprovals(Task $task): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM approval WHERE task_id = ?', [$task->getId()]);
    }

    /**
     * @return list<string> the files currently in the storage directory
     */
    private function storedFiles(): array
    {
        $directory = self::storageDirectory();
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
