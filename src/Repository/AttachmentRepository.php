<?php

namespace App\Repository;

use App\Entity\Attachment;
use App\Domain\Attachment\AttachmentContext;
use App\Entity\Comment;
use App\Entity\Task;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Attachment>
 */
class AttachmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Attachment::class);
    }

    /**
     * Attachments of the task outside comments (contexts task, description, dod), in creation
     * order (then by id).
     *
     * @return list<Attachment>
     */
    public function findDirectByTask(Task $task): array
    {
        /** @var list<Attachment> */
        return $this->createQueryBuilder('attachment')
            ->where('attachment.task = :task')
            ->andWhere('attachment.context <> :comment')
            ->setParameter('task', $task)
            ->setParameter('comment', AttachmentContext::Comment->value)
            ->orderBy('attachment.createdAt', 'ASC')
            ->addOrderBy('attachment.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Every attachment of the task, all contexts (comment attachments included), e.g. to
     * delete their files along with the task (TASK 034).
     *
     * @return list<Attachment>
     */
    public function findAllByTask(Task $task): array
    {
        /** @var list<Attachment> */
        return $this->createQueryBuilder('attachment')
            ->where('attachment.task = :task')
            ->setParameter('task', $task)
            ->orderBy('attachment.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Attachments of the comment, in creation order (then by id).
     *
     * @return list<Attachment>
     */
    public function findByComment(Comment $comment): array
    {
        /** @var list<Attachment> */
        return $this->createQueryBuilder('attachment')
            ->where('attachment.comment = :comment')
            ->setParameter('comment', $comment)
            ->orderBy('attachment.createdAt', 'ASC')
            ->addOrderBy('attachment.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Attachments of several comments in one query (comment lists), each list in creation
     * order (then by id), keyed by comment id; comments without attachments are absent.
     *
     * @param list<Comment> $comments
     *
     * @return array<int, list<Attachment>>
     */
    public function findByComments(array $comments): array
    {
        if ([] === $comments) {
            return [];
        }

        /** @var list<Attachment> $attachments */
        $attachments = $this->createQueryBuilder('attachment')
            ->where('attachment.comment IN (:comments)')
            ->setParameter('comments', $comments)
            ->orderBy('attachment.createdAt', 'ASC')
            ->addOrderBy('attachment.id', 'ASC')
            ->getQuery()
            ->getResult();

        $byComment = [];
        foreach ($attachments as $attachment) {
            $byComment[(int) $attachment->getComment()?->getId()][] = $attachment;
        }

        return $byComment;
    }
}
