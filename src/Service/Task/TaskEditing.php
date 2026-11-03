<?php

namespace App\Service\Task;

use App\Domain\Attachment\AttachmentContext;
use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Domain\Task\Exception\InvalidStoryPointsException;
use App\Domain\Task\Exception\InvalidTaskTitleException;
use App\Domain\Task\StoryPoints;
use App\Domain\Task\TaskTitle;
use App\Entity\Developer;
use App\Entity\Task;
use App\Service\RichText\RichTextValidator;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Task editing use case (API and, later, MCP): title, description and DoD (TASK 027), story
 * points (TASK 028: App\Domain\Task\StoryPoints rules; the mandatory rule of the team is not
 * checked here, only when the task enters a sprint).
 *
 * Partial (see TaskEditCommand) and atomic: everything is validated first, then applied and
 * flushed, so a refusal changes neither the entity nor the database. Any developer may edit
 * any task (archived ones included); $actor is the author of the change (history, later).
 * Rich text documents are validated by RichTextValidator (images / attachments of the same
 * task, in the description resp. DoD context) and stored exactly as given.
 */
final class TaskEditing
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RichTextValidator $richText,
    ) {
    }

    /**
     * @throws InvalidTaskTitleException   blank (after trim) or longer than 255 characters
     * @throws InvalidRichTextException    invalid description or DoD
     * @throws InvalidStoryPointsException negative or not finite story points
     */
    public function edit(Task $task, Developer $actor, TaskEditCommand $command): void
    {
        $title = null === $command->title ? null : TaskTitle::normalize($command->title);
        if ($command->descriptionProvided) {
            $this->richText->validate($command->description, $task, AttachmentContext::Description);
        }
        if ($command->dodProvided) {
            $this->richText->validate($command->dod, $task, AttachmentContext::Dod);
        }
        if ($command->storyPointsProvided) {
            StoryPoints::assertValid($command->storyPoints);
        }

        if (null !== $title) {
            $task->setTitle($title);
        }
        if ($command->descriptionProvided) {
            $task->setDescription($command->description);
        }
        if ($command->dodProvided) {
            $task->setDod($command->dod);
        }
        if ($command->storyPointsProvided) {
            $task->setStoryPoints($command->storyPoints);
        }

        $this->entityManager->flush();
    }
}
