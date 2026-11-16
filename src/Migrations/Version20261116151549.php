<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * TASK 177: status at the start of the sprint for the occurrences added during a sprint before the
 * TASK 122 (sprint_occurrence.status_at_start NULL), then the column becomes NOT NULL.
 *
 * Rule (product decision to validate): the status entered in the sprint is
 * - 'todo' when it is the first participation of the task (no occurrence of the task in a sprint
 *   started earlier; sprints are ordered by started_at, then id);
 * - otherwise the status_at_end of the previous participation (the occurrence of the task in the sprint
 *   started just before). An abnormal NULL status_at_end (sprint not closed or inconsistent data)
 *   falls back to 'todo'.
 * Rows already filled are left untouched.
 *
 * Down: the column becomes nullable again and only the rows filled by up() are set back to NULL:
 * the occurrences added after the sprint start (added_after_start) before the TASK 122 implementation
 * (added_at earlier than 2026-11-09 15:31:10 UTC, commit c9aea6b), which were all NULL until then.
 */
final class Version20261116151549 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fill sprint_occurrence.status_at_start of the old occurrences and make it NOT NULL';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE sprint_occurrence AS occurrence
            SET status_at_start = COALESCE(
                (
                    SELECT previous.status_at_end
                    FROM sprint_occurrence AS previous
                    JOIN sprint AS previous_sprint ON previous_sprint.id = previous.sprint_id
                    WHERE previous.task_id = occurrence.task_id
                      AND (previous_sprint.started_at, previous_sprint.id) < (current_sprint.started_at, current_sprint.id)
                    ORDER BY previous_sprint.started_at DESC, previous_sprint.id DESC
                    LIMIT 1
                ),
                'todo'
            )
            FROM sprint AS current_sprint
            WHERE current_sprint.id = occurrence.sprint_id
              AND occurrence.status_at_start IS NULL
            SQL);
        $this->addSql('ALTER TABLE sprint_occurrence ALTER status_at_start SET NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sprint_occurrence ALTER status_at_start DROP NOT NULL');
        $this->addSql("UPDATE sprint_occurrence SET status_at_start = NULL WHERE added_after_start = true AND added_at < '2026-11-09 15:31:10+00'");
    }
}
