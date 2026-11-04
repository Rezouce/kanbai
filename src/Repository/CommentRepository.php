<?php

namespace App\Repository;

use App\Entity\Comment;
use App\Entity\Sprint;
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
     * Comments associated with the occurrences of the sprint (closing comments), in the order of
     * the occurrences (see SprintOccurrenceRepository::findBySprint()), with their authors.
     *
     * @return list<Comment>
     */
    public function findBySprint(Sprint $sprint): array
    {
        /** @var list<Comment> */
        return $this->createQueryBuilder('comment')
            ->addSelect('author', 'occurrence', 'sprint')
            ->join('comment.author', 'author')
            ->join('comment.sprintOccurrence', 'occurrence')
            ->join('occurrence.sprint', 'sprint')
            ->where('occurrence.sprint = :sprint')
            ->setParameter('sprint', $sprint)
            ->orderBy('occurrence.addedAt', 'ASC')
            ->addOrderBy('occurrence.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Comments of the task, oldest first (then by id for equal dates), with their authors and, for a closing comment, its sprint.
     *
     * @return list<Comment>
     */
    public function findByTask(Task $task): array
    {
        /** @var list<Comment> */
        return $this->createQueryBuilder('comment')
            ->addSelect('author', 'occurrence', 'sprint')
            ->join('comment.author', 'author')
            ->leftJoin('comment.sprintOccurrence', 'occurrence')
            ->leftJoin('occurrence.sprint', 'sprint')
            ->where('comment.task = :task')
            ->setParameter('task', $task)
            ->orderBy('comment.createdAt', 'ASC')
            ->addOrderBy('comment.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
