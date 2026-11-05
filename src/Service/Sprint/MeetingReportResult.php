<?php

namespace App\Service\Sprint;

use App\Dto\TeamView;

final readonly class MeetingReportResult
{
    /**
     * @param array{id: int|null, number: int, name: string, team: TeamView, startedAt: string|null, endedAt: string|null} $sprint
     * @param list<MeetingReportRow>                                                                                         $rows
     */
    public function __construct(
        public array $sprint,
        public array $rows,
    ) {
    }
}
