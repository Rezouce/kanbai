<?php

namespace App\Controller\Api;

use App\Domain\Attachment\Exception\AnonymizationNotConfirmedException;
use App\Domain\Attachment\Exception\AttachmentStillReferencedException;
use App\Domain\Attachment\Exception\CommentAttachmentNotEditableException;
use App\Domain\Attachment\Exception\InvalidAttachmentContextException;
use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\TaskLockedAfterClosingException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Dto\AttachmentDiscardRequest;
use App\Dto\AttachmentUploadRequest;
use App\Entity\Developer;
use App\Repository\AttachmentRepository;
use App\Repository\TaskRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Attachment\AttachmentViewFactory;
use App\Service\Attachment\TaskAttachments;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Attachments of tasks (authenticated, any developer). Logic in
 * App\Service\Attachment\TaskAttachments, JSON built by AttachmentViewFactory.
 * Comment attachments are listed/added with their comment (TASK 030) but downloaded here.
 */
final class AttachmentController extends AbstractController
{
    private const string TASK_NOT_FOUND = 'Task not found.';
    private const string NOT_FOUND = 'Attachment not found.';
    private const string FILE_REQUIRED = 'A file is required (multipart field "file").';

    public function __construct(
        private readonly AttachmentRepository $attachments,
        private readonly AttachmentViewFactory $views,
    ) {
    }

    /**
     * Attachments of the task outside comments, in creation order.
     */
    #[Route('/api/tasks/{id}/attachments', name: 'api_task_attachment_list', requirements: ['id' => Requirement::DIGITS], methods: ['GET'], format: 'json')]
    public function list(int $id, TaskRepository $tasks): JsonResponse
    {
        $task = $tasks->find($id);
        if (null === $task) {
            return $this->error(self::TASK_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->views->createList($this->attachments->findDirectByTask($task)));
    }

    /**
     * Adds a file (multipart: "file", "anonymized", optional "context") -> 201.
     */
    #[Route('/api/tasks/{id}/attachments', name: 'api_task_attachment_add', requirements: ['id' => Requirement::DIGITS], methods: ['POST'], format: 'json')]
    public function add(
        int $id,
        #[CurrentUser] Developer $developer,
        #[MapRequestPayload(acceptFormat: 'form', mapWhenEmpty: true)] AttachmentUploadRequest $request,
        TaskRepository $tasks,
        TaskAttachments $taskAttachments,
        #[MapUploadedFile] ?UploadedFile $file = null,
    ): JsonResponse {
        $task = $tasks->find($id);
        if (null === $task) {
            return $this->error(self::TASK_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }
        if (null === $file || !$file->isValid()) {
            return $this->error(self::uploadError($file), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $attachment = $taskAttachments->add($task, $developer, $request->context(), $file, $file->getClientOriginalName(), $request->isAnonymized());
        } catch (AnonymizationNotConfirmedException|InvalidAttachmentContextException $e) {
            return $this->error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TaskNotFoundException) {
            return $this->error(self::TASK_NOT_FOUND, Response::HTTP_NOT_FOUND);
        } catch (ArchivedTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ArchivedTaskException::CODE], Response::HTTP_CONFLICT);
        } catch (TaskLockedAfterClosingException $e) {
            return $this->lockedAfterClosing($e);
        } catch (TaskLockedInActiveSprintException $e) {
            return $this->error($e->getMessage(), Response::HTTP_CONFLICT);
        }

        return $this->json($this->views->create($attachment), Response::HTTP_CREATED);
    }

    /**
     * TASK 197: abandons the files uploaded by the rich text editor and never saved (JSON body
     * {"attachmentIds": [int]}) -> 204. Only unreferenced attachments of this task in the
     * description / dod contexts are deleted, any other id is silently ignored. 422 without a list
     * of integers; 409 for an archived or locked task (like a deletion).
     */
    #[Route('/api/tasks/{id}/attachments/discard', name: 'api_task_attachment_discard', requirements: ['id' => Requirement::DIGITS], methods: ['POST'], format: 'json')]
    public function discard(
        int $id,
        #[CurrentUser] Developer $developer,
        #[MapRequestPayload] AttachmentDiscardRequest $payload,
        TaskRepository $tasks,
        TaskAttachments $taskAttachments,
    ): Response {
        $task = $tasks->find($id);
        if (null === $task) {
            return $this->error(self::TASK_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        try {
            $taskAttachments->discardUnsaved($task, $developer, array_values($payload->attachmentIds ?? []));
        } catch (TaskNotFoundException) {
            return $this->error(self::TASK_NOT_FOUND, Response::HTTP_NOT_FOUND);
        } catch (ArchivedTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ArchivedTaskException::CODE], Response::HTTP_CONFLICT);
        } catch (TaskLockedAfterClosingException $e) {
            return $this->lockedAfterClosing($e);
        } catch (TaskLockedInActiveSprintException $e) {
            return $this->error($e->getMessage(), Response::HTTP_CONFLICT);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * The stored bytes, always as a download (sanitized filename, no MIME sniffing).
     */
    #[Route('/api/attachments/{id}', name: 'api_attachment_download', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function download(int $id, AttachmentStorage $storage): Response
    {
        $attachment = $this->attachments->find($id);
        $path = null === $attachment ? null : $storage->path($attachment);
        if (null === $attachment || null === $path || !is_file($path)) {
            return $this->error(self::NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        $response = new BinaryFileResponse($path, public: false);
        $response->headers->set('Content-Type', $attachment->getMimeType());
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            self::downloadName($attachment->getOriginalName()),
            self::asciiFallback($attachment->getOriginalName()),
        );

        return $response;
    }

    /**
     * 204; comment attachments: 409 (edit or delete the comment).
     */
    #[Route('/api/attachments/{id}', name: 'api_attachment_delete', requirements: ['id' => Requirement::DIGITS], methods: ['DELETE'], format: 'json')]
    public function delete(int $id, #[CurrentUser] Developer $developer, TaskAttachments $taskAttachments): Response
    {
        $attachment = $this->attachments->find($id);
        if (null === $attachment) {
            return $this->error(self::NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        try {
            $taskAttachments->delete($attachment, $developer);
        } catch (TaskNotFoundException) {
            return $this->error(self::TASK_NOT_FOUND, Response::HTTP_NOT_FOUND);
        } catch (ArchivedTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ArchivedTaskException::CODE], Response::HTTP_CONFLICT);
        } catch (TaskLockedAfterClosingException $e) {
            return $this->lockedAfterClosing($e);
        } catch (AttachmentStillReferencedException $e) {
            return $this->json(['error' => $e->getMessage(), 'referencedBy' => $e->getContexts()], Response::HTTP_CONFLICT);
        } catch (CommentAttachmentNotEditableException|TaskLockedInActiveSprintException $e) {
            return $this->error($e->getMessage(), Response::HTTP_CONFLICT);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Replaces the file (multipart: "file", "anonymized") -> 200 the NEW attachment.
     */
    #[Route('/api/attachments/{id}/replace', name: 'api_attachment_replace', requirements: ['id' => Requirement::DIGITS], methods: ['POST'], format: 'json')]
    public function replace(
        int $id,
        #[CurrentUser] Developer $developer,
        #[MapRequestPayload(acceptFormat: 'form', mapWhenEmpty: true)] AttachmentUploadRequest $request,
        TaskAttachments $taskAttachments,
        #[MapUploadedFile] ?UploadedFile $file = null,
    ): JsonResponse {
        $attachment = $this->attachments->find($id);
        if (null === $attachment) {
            return $this->error(self::NOT_FOUND, Response::HTTP_NOT_FOUND);
        }
        if (null === $file || !$file->isValid()) {
            return $this->error(self::uploadError($file), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $replacement = $taskAttachments->replace($attachment, $developer, $file, $file->getClientOriginalName(), $request->isAnonymized());
        } catch (AnonymizationNotConfirmedException $e) {
            return $this->error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TaskNotFoundException) {
            return $this->error(self::TASK_NOT_FOUND, Response::HTTP_NOT_FOUND);
        } catch (ArchivedTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => ArchivedTaskException::CODE], Response::HTTP_CONFLICT);
        } catch (TaskLockedAfterClosingException $e) {
            return $this->lockedAfterClosing($e);
        } catch (CommentAttachmentNotEditableException|TaskLockedInActiveSprintException $e) {
            return $this->error($e->getMessage(), Response::HTTP_CONFLICT);
        }

        return $this->json($this->views->create($replacement));
    }

    /**
     * Missing file, or an upload refused by PHP (size limits are the server's: upload_max_filesize...).
     */
    private static function uploadError(?UploadedFile $file): string
    {
        return null === $file ? self::FILE_REQUIRED : $file->getErrorMessage();
    }

    /**
     * The original name without path separators, quotes, "%" (refused by makeDisposition())
     * nor control characters (no header injection); "download" when nothing is left.
     */
    private static function downloadName(string $originalName): string
    {
        $name = trim((string) preg_replace('~[/\\\\"%\x00-\x1F\x7F]+~u', '_', mb_scrub($originalName, 'UTF-8')));

        return '' === $name ? 'download' : $name;
    }

    /**
     * ASCII-only variant for the plain "filename" parameter.
     */
    private static function asciiFallback(string $originalName): string
    {
        $name = trim((string) preg_replace('~[^\x20-\x7E]+~u', '_', self::downloadName($originalName)));

        return '' === $name ? 'download' : $name;
    }

    private function lockedAfterClosing(TaskLockedAfterClosingException $e): JsonResponse
    {
        return $this->json(['error' => $e->getMessage(), 'code' => TaskLockedAfterClosingException::CODE], Response::HTTP_CONFLICT);
    }

    private function error(string $message, int $status): JsonResponse
    {
        return $this->json(['error' => $message], $status);
    }
}
