<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * TASK 156: project, title and assignees of the task frozen on the sprint occurrence at the closing
 * of the sprint (SprintOccurrence::recordClosing()). The columns are empty while the sprint is active.
 *
 * Data: no history of the task exists, so the occurrences of the sprints already closed
 * (sprint.ended_at IS NOT NULL) are filled from the CURRENT state of the tasks at the time of the
 * migration (title, project, assignees ordered by assigned_at then id). Changes made to a task
 * between the closing of its sprint and this migration cannot be recovered.
 */
final class Version20261116082814 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Freeze project, title and assignees on sprint occurrences at the sprint closing';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sprint_occurrence ADD title_at_closing VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE sprint_occurrence ADD assignee_ids_at_closing JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE sprint_occurrence ADD project_at_closing_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE sprint_occurrence ADD CONSTRAINT FK_C89E6005A64EB072 FOREIGN KEY (project_at_closing_id) REFERENCES project (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_C89E6005A64EB072 ON sprint_occurrence (project_at_closing_id)');

        // Closed sprints: current state of the tasks (no history available).
        $this->addSql(<<<'SQL'
            UPDATE sprint_occurrence AS occurrence
            SET title_at_closing = task.title,
                project_at_closing_id = task.project_id,
                assignee_ids_at_closing = COALESCE(
                    (
                        SELECT json_agg(assignment.developer_id ORDER BY assignment.assigned_at, assignment.id)
                        FROM task_assignment AS assignment
                        WHERE assignment.task_id = task.id
                    ),
                    '[]'::json
                )
            FROM task, sprint
            WHERE task.id = occurrence.task_id
              AND sprint.id = occurrence.sprint_id
              AND sprint.ended_at IS NOT NULL
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sprint_occurrence DROP CONSTRAINT FK_C89E6005A64EB072');
        $this->addSql('DROP INDEX IDX_C89E6005A64EB072');
        $this->addSql('ALTER TABLE sprint_occurrence DROP title_at_closing');
        $this->addSql('ALTER TABLE sprint_occurrence DROP assignee_ids_at_closing');
        $this->addSql('ALTER TABLE sprint_occurrence DROP project_at_closing_id');
    }
}
