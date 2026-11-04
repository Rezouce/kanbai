<?php

namespace App\Service\Comment;

use App\Dto\CommentView;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Repository\AttachmentRepository;
use App\Service\Attachment\AttachmentViewFactory;
use App\Service\Developer\DeveloperViewFactory;

/**
 * Builds the comment JSON (App\Dto\CommentView): the single place shaping a comment for the
 * API. Attachments use the attachment JSON of TASK 029 (AttachmentViewFactory), in creation
 * order; dates are ISO 8601 in UTC with milliseconds, like tasks and attachments.
 */
final class CommentViewFactory
{
    private const string DATE_FORMAT = \DateTimeInterface::RFC3339_EXTENDED;

    public function __construct(
        private readonly AttachmentRepository $attachments,
        private readonly AttachmentViewFactory $attachmentViews,
        private readonly DeveloperViewFactory $developerViews,
    ) {
    }

    public function create(Comment $comment): CommentView
    {
        return $this->build($comment, $this->attachments->findByComment($comment));
    }

    /**
     * One attachment query for the whole list.
     *
     * @param list<Comment> $comments
     *
     * @return list<CommentView>
     */
    public function createList(array $comments): array
    {
        $attachments = $this->attachments->findByComments($comments);

        $views = [];
        foreach ($comments as $comment) {
            $views[] = $this->build($comment, $attachments[(int) $comment->getId()] ?? []);
        }

        return $views;
    }

    /**
     * @param list<Attachment> $attachments
     */
    private function build(Comment $comment, array $attachments): CommentView
    {
        return new CommentView(
            id: (int) $comment->getId(),
            author: $this->developerViews->createSummary($comment->getAuthor()),
            content: $comment->getContent(),
            attachments: $this->attachmentViews->createList($attachments),
            sprintOccurrence: self::occurrenceJson($comment),
            createdAt: self::formatDate($comment->getCreatedAt()),
            updatedAt: self::formatDate($comment->getUpdatedAt()),
        );
    }

    /**
     * @return array{id: int, sprint: array{id: int, number: int, name: string}}|null
     */
    private static function occurrenceJson(Comment $comment): ?array
    {
        $occurrence = $comment->getSprintOccurrence();
        if (null === $occurrence) {
            return null;
        }
        $sprint = $occurrence->getSprint();

        return [
            'id' => (int) $occurrence->getId(),
            'sprint' => ['id' => (int) $sprint->getId(), 'number' => $sprint->getNumber(), 'name' => $sprint->getName()],
        ];
    }

    private static function formatDate(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format(self::DATE_FORMAT);
    }
}
