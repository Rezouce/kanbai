<?php

namespace App\Service\Sprint;

use App\Dto\DeveloperSummaryView;

/**
 * A comment relevant to a participation: kind is "blockage", "closing" or "archive".
 */
final readonly class MeetingReportComment
{
    public function __construct(
        public string $kind,
        public string $text,
        public ?DeveloperSummaryView $author,
        public ?string $at,
    ) {
    }
}
