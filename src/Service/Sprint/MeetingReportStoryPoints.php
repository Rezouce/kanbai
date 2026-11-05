<?php

namespace App\Service\Sprint;

final readonly class MeetingReportStoryPoints
{
    public function __construct(
        public ?float $planned,
        public ?float $initialTotal,
        public ?float $done,
        public ?float $revisedRemaining,
        public ?float $revisedTotal,
    ) {
    }
}
