<?php

namespace App\Controller\Api;

use App\Entity\Comment;
use App\Repository\CommentRepository;
use App\Repository\SprintRepository;
use App\Service\Comment\CommentViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * History of the story points modification comments of a sprint (authenticated, read only). The
 * comments are regular comments (App\Entity\Comment) associated with the occurrences of the sprint.
 */
final class SprintClosingCommentController extends AbstractController
{
    public function __construct(
        private readonly SprintRepository $sprints,
        private readonly CommentRepository $comments,
        private readonly CommentViewFactory $views,
    ) {
    }

    /**
     * 200 {"sprint": {"id", "number", "name"}, "items": [{"taskId", "comment": comment JSON}]},
     * in the order of the occurrences of the sprint. 404 {"error"}: unknown sprint.
     */
    #[Route('/api/sprints/{id}/closing-comments', name: 'api_sprint_closing_comments', requirements: ['id' => Requirement::DIGITS], methods: ['GET'], format: 'json')]
    public function list(int $id): JsonResponse
    {
        $sprint = $this->sprints->find($id);
        if (null === $sprint) {
            return $this->json(['error' => 'Sprint not found.'], Response::HTTP_NOT_FOUND);
        }

        $comments = $this->comments->findBySprint($sprint);
        $views = $this->views->createList($comments);

        return $this->json([
            'sprint' => ['id' => $sprint->getId(), 'number' => $sprint->getNumber(), 'name' => $sprint->getName()],
            'items' => array_map(static fn (Comment $comment, mixed $view): array => [
                'taskId' => $comment->getTask()->getId(),
                'comment' => $view,
            ], $comments, $views),
        ]);
    }
}
