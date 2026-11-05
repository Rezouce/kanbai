<?php

namespace App\Service\Sprint;

use App\Dto\DeveloperSummaryView;
use App\Dto\ReferenceView;

/**
 * One participation of the meeting view; serialized as is (property order is the JSON key order).
 */
final readonly class MeetingReportRow
{
    /**
     * @param array{id: int, name: string} $type
     * @param list<DeveloperSummaryView>   $assignees
     * @param list<MeetingReportComment>   $comments
     */
    public function __construct(
        public int $id,
        public ReferenceView $project,
        public string $title,
        public array $type,
        public array $assignees,
        public bool $addedAfterStart,
        public ?string $statusAtStart,
        public ?string $statusAtEnd,
        public string $expectedStatus,
        public MeetingReportStoryPoints $storyPoints,
        public array $comments,
    ) {
    }
}
