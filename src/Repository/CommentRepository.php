<?php

namespace App\Repository;

use App\Entity\Comment;
use App\Entity\Task;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Comment>
 */
class CommentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Comment::class);
    }

    /**
     * Comments of the task, oldest first (then by id for equal dates), with their authors.
     *
     * @return list<Comment>
     */
    public function findByTask(Task $task): array
    {
        /** @var list<Comment> */
        return $this->createQueryBuilder('comment')
            ->addSelect('author')
            ->join('comment.author', 'author')
            ->where('comment.task = :task')
            ->setParameter('task', $task)
            ->orderBy('comment.createdAt', 'ASC')
            ->addOrderBy('comment.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
