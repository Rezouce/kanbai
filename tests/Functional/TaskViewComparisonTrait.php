<?php

namespace App\Tests\Functional;

/**
 * GET /api/tasks/{id} adds the detail keys (approvals, comments, attachments, blockages, actions)
 * to the TaskView, whereas a mutation of the task (PATCH, POST, PUT, DELETE) answers with the
 * TaskView alone. Comparing the two whole arrays is therefore wrong: this trait checks that the
 * detail carries every key of the mutation response, and that each of these keys has the same value.
 */
trait TaskViewComparisonTrait
{
    /**
     * @param array<mixed> $taskView the TaskView answered by the mutation
     * @param array<mixed> $detail   the GET /api/tasks/{id} answer of the same task
     */
    private static function assertTaskViewSameAsDetail(array $taskView, array $detail): void
    {
        self::assertSame([], array_keys(array_diff_key($taskView, $detail)), 'GET /api/tasks/{id} lacks TaskView keys.');
        self::assertSame($taskView, array_intersect_key($detail, $taskView));
    }
}
