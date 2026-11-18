<?php

namespace App\Service\Task;

use App\Domain\Attachment\Exception\InvalidFileDataException;
use App\Domain\Attachment\InlineFiles;
use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Domain\RichText\PlainTextDocument;
use App\Domain\RichText\PlainTextExtractor;
use App\Domain\Task\Exception\InvalidTaskTeamException;
use App\Dto\TaskView;
use App\Entity\Developer;
use App\Entity\Team;
use App\Repository\DeveloperRepository;
use App\Repository\TeamRepository;

/**
 * Task creation for the MCP: acts on behalf of the developer of the token, on top of TaskCreation
 * (which owns every creation rule: title, project, team, type, rich text, position, locks).
 * It only adds what is specific to the MCP:
 * - the team must be one of the developer's teams: membership is checked under the team lock of
 *   TaskCreation (a guard), on the reloaded members, before the archived check; an unknown team
 *   and a team the developer is not a member of give the same refusal (notMember);
 * - the developer must still be active: checked in the same guard, on his row of the database
 *   (the authenticated entity may be stale; InactiveDeveloperException, TASK 200);
 * - the project is given by id only; no story points, no assignees;
 * - the DoD is required: a document with some non-blank text;
 * - no anonymization confirmation: a new task has no attachment, the API does not ask for one
 *   either at creation.
 */
final readonly class McpTaskCreation
{
    public function __construct(
        private TaskCreation $creation,
        private TaskViewFactory $views,
        private TeamRepository $teams,
        private DeveloperRepository $developers,
    ) {
    }

    /**
     * @param array<string, mixed>      $dod         TipTap JSON document with some text
     * @param array<string, mixed>|null $description TipTap JSON document
     * @param list<array{name: string, data: string}>|null $files base64 files, referenced by "fileIndex" from the
     *                                                            documents (TASK 105); unreferenced ones become
     *                                                            attachments of the task
     *
     * @throws InvalidFileDataException invalid base64
     *
     * @throws InvalidTaskTeamException team unknown or not one of the developer's (same message), or archived
     * @throws InvalidRichTextException empty DoD, or invalid description / DoD
     *                                  (plus the other TaskCreation refusals)
     */
    public function create(Developer $developer, string $title, int $teamId, int $typeId, int $projectId, array $dod, ?array $description = null, ?array $files = null): TaskView
    {
        $decoded = InlineFiles::decode($files);
        // An unknown team and a team of which the developer is not a member are indistinguishable.
        if (null === $this->teams->find($teamId)) {
            throw InvalidTaskTeamException::notMember($teamId);
        }
        if (PlainTextDocument::isBlank(PlainTextExtractor::fromDocument($dod))) {
            throw InvalidRichTextException::emptyRequired('DoD');
        }

        return $this->views->create($this->creation->create($developer, new TaskCreationCommand(
            title: $title,
            teamId: $teamId,
            typeId: $typeId,
            projectId: $projectId,
            description: $description,
            dod: $dod,
            files: $decoded,
        ), function (Team $locked) use ($developer, $teamId): void {
            // Under the team lock, on the row of the database: the authenticated entity may be stale (TASK 200).
            if (!$this->developers->isActive((int) $developer->getId())) {
                throw InactiveDeveloperException::forDeveloper($developer->getId());
            }
            // Under the team lock, on the members reloaded from the database.
            if (!$locked->hasMember($developer)) {
                throw InvalidTaskTeamException::notMember($teamId);
            }
        }));
    }
}
