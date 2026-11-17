<?php

namespace App\Controller\Api;

use App\Domain\Attachment\Exception\AnonymizationNotConfirmedException;
use App\Domain\Comment\Exception\ClosingCommentImmutableException;
use App\Domain\Comment\Exception\EmptyCommentException;
use App\Domain\Comment\Exception\NotCommentAuthorException;
use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Dto\AttachmentUploadRequest;
use App\Dto\CommentRequest;
use App\Entity\Developer;
use App\Repository\CommentRepository;
use App\Repository\TaskRepository;
use App\Service\Attachment\AttachmentViewFactory;
use App\Service\Comment\Comments;
use App\Service\Comment\CommentViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Comments of tasks (authenticated, any developer may comment; only the author may change a
 * comment). Logic in App\Service\Comment\Comments, JSON built by CommentViewFactory
 * (App\Dto\CommentView). Comment attachments are downloaded with GET /api/attachments/{id}.
 */
final class CommentController extends AbstractController
{
    private const string TASK_NOT_FOUND = 'Task not found.';
    private const string NOT_FOUND = 'Comment not found.';
    private const string CONTENT_REQUIRED = 'The comment content is required (a rich text document).';
    private const string FILE_REQUIRED = 'A file is required (multipart field "file").';

    public function __construct(
        private readonly Comments $comments,
        private readonly CommentRepository $commentRepository,
        private readonly CommentViewFactory $views,
    ) {
    }

    /**
     * Comments of the task (archived tasks too), oldest first.
     */
    #[Route('/api/tasks/{id}/comments', name: 'api_task_comment_list', requirements: ['id' => Requirement::DIGITS], methods: ['GET'], format: 'json')]
    public function list(int $id, TaskRepository $tasks): JsonResponse
    {
        $task = $tasks->find($id);
        if (null === $task) {
            return $this->error(self::TASK_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->views->createList($this->commentRepository->findByTask($task)));
    }

    /**
     * {"content"} -> 201 the comment. 404 {"error"}: unknown task, or deleted meanwhile. 422 {"error"}: missing, empty or invalid content.
     */
    #[Route('/api/tasks/{id}/comments', name: 'api_task_comment_add', requirements: ['id' => Requirement::DIGITS], methods: ['POST'], format: 'json')]
    public function add(
        int $id,
        #[CurrentUser] Developer $developer,
        #[MapRequestPayload] CommentRequest $payload,
        TaskRepository $tasks,
    ): JsonResponse {
        $task = $tasks->find($id);
        if (null === $task) {
            return $this->error(self::TASK_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }
        if (null === $payload->content) {
            return $this->error(self::CONTENT_REQUIRED, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $comment = $this->comments->add($task, $developer, $payload->content);
        } catch (InvalidRichTextException|EmptyCommentException $e) {
            return $this->error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TaskNotFoundException) {
            return $this->error(self::TASK_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->views->create($comment), Response::HTTP_CREATED);
    }

    /**
     * {"content"} -> 200 the comment. 403: not the author; 422 as for creation.
     */
    #[Route('/api/comments/{id}', name: 'api_comment_update', requirements: ['id' => Requirement::DIGITS], methods: ['PATCH'], format: 'json')]
    public function update(int $id, #[CurrentUser] Developer $developer, #[MapRequestPayload] CommentRequest $payload): JsonResponse
    {
        $comment = $this->commentRepository->find($id);
        if (null === $comment) {
            return $this->error(self::NOT_FOUND, Response::HTTP_NOT_FOUND);
        }
        if (null === $payload->content) {
            return $this->error(self::CONTENT_REQUIRED, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->comments->edit($comment, $developer, $payload->content);
        } catch (ClosingCommentImmutableException $e) {
            return $this->error($e->getMessage(), Response::HTTP_CONFLICT);
        } catch (NotCommentAuthorException $e) {
            return $this->error($e->getMessage(), Response::HTTP_FORBIDDEN);
        } catch (InvalidRichTextException|EmptyCommentException $e) {
            return $this->error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->views->create($comment));
    }

    /**
     * 204; the comment and its attachments (rows and files) are deleted for good. 403: not the author.
     */
    #[Route('/api/comments/{id}', name: 'api_comment_delete', requirements: ['id' => Requirement::DIGITS], methods: ['DELETE'], format: 'json')]
    public function delete(int $id, #[CurrentUser] Developer $developer): Response
    {
        $comment = $this->commentRepository->find($id);
        if (null === $comment) {
            return $this->error(self::NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        try {
            $this->comments->delete($comment, $developer);
        } catch (ClosingCommentImmutableException $e) {
            return $this->error($e->getMessage(), Response::HTTP_CONFLICT);
        } catch (NotCommentAuthorException $e) {
            return $this->error($e->getMessage(), Response::HTTP_FORBIDDEN);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Adds a file (multipart: "file", "anonymized") -> 201 the attachment (context comment).
     * 403: not the author; 422: missing file or anonymization confirmation.
     */
    #[Route('/api/comments/{id}/attachments', name: 'api_comment_attachment_add', requirements: ['id' => Requirement::DIGITS], methods: ['POST'], format: 'json')]
    public function addAttachment(
        int $id,
        #[CurrentUser] Developer $developer,
        #[MapRequestPayload(acceptFormat: 'form', mapWhenEmpty: true)] AttachmentUploadRequest $request,
        AttachmentViewFactory $attachmentViews,
        #[MapUploadedFile] ?UploadedFile $file = null,
    ): JsonResponse {
        $comment = $this->commentRepository->find($id);
        if (null === $comment) {
            return $this->error(self::NOT_FOUND, Response::HTTP_NOT_FOUND);
        }
        if (null === $file || !$file->isValid()) {
            return $this->error(null === $file ? self::FILE_REQUIRED : $file->getErrorMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $attachment = $this->comments->addAttachment($comment, $developer, $file, $file->getClientOriginalName(), $request->isAnonymized());
        } catch (ClosingCommentImmutableException $e) {
            return $this->error($e->getMessage(), Response::HTTP_CONFLICT);
        } catch (NotCommentAuthorException $e) {
            return $this->error($e->getMessage(), Response::HTTP_FORBIDDEN);
        } catch (AnonymizationNotConfirmedException $e) {
            return $this->error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($attachmentViews->create($attachment), Response::HTTP_CREATED);
    }

    private function error(string $message, int $status): JsonResponse
    {
        return $this->json(['error' => $message], $status);
    }
}
