<?php

namespace App\Domain\Task;

/**
 * Pure decision of the approval reset after an edit (TASK 031, TASK 115): ALL approvals are
 * removed iff the content (title, description, DoD, story points) actually changed AND the task
 * was Ready for work BEFORE any change of the operation AND it is in the backlog (not in an
 * active sprint). A type change of the same operation is deliberately not an input: readiness is
 * evaluated with the former type.
 */
final class ApprovalResetRule
{
    private function __construct()
    {
    }

    public static function mustReset(bool $contentChanged, bool $wasReadyBeforeChange, bool $inActiveSprint): bool
    {
        return $contentChanged && $wasReadyBeforeChange && !$inActiveSprint;
    }
}
