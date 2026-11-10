<?php

namespace App\Dto;

use App\Domain\Kanban\Exception\InvalidKanbanFilterException;
use App\Domain\Task\TaskStatus;

/**
 * Combinable task filters (repeated query parameters: project, type, assignee, team, status) of
 * GET /api/teams/{id}/kanban, GET /api/teams/{id}/backlog and GET /api/sprints/{id} (closed sprint)
 * and GET /api/sprints/{id}/meeting-report. On a closed sprint the team filter applies to the team
 * of the sprint, not to the current team of the task. The values of one parameter are ORed, the parameters are ANDed; an empty list
 * means no filter. Built by fromQueryString(), which rejects invalid values (422).
 *
 * Bound by hand rather than with #[MapQueryString]: PHP's own parser keeps only the last value of
 * a repeated parameter (?project=1&project=2), and an invalid value must answer 422 with the
 * {"error"} body, which the query binding does not produce.
 */
final readonly class TaskFilters
{
    /**
     * @param list<int>        $projectIds
     * @param list<int>        $typeIds
     * @param list<int>        $assigneeIds
     * @param list<int>        $teamIds
     * @param list<TaskStatus> $statuses
     */
    public function __construct(
        public array $projectIds = [],
        public array $typeIds = [],
        public array $assigneeIds = [],
        public array $teamIds = [],
        public array $statuses = [],
    ) {
    }

    /**
     * @param string $queryString the raw query string, repeated keys kept (the QUERY_STRING server value: Request::getQueryString() normalizes it and drops all but the last value)
     *
     * @throws InvalidKanbanFilterException
     */
    public static function fromQueryString(string $queryString): self
    {
        $params = self::parameters($queryString);

        return new self(
            projectIds: self::ids($params, 'project'),
            typeIds: self::ids($params, 'type'),
            assigneeIds: self::ids($params, 'assignee'),
            teamIds: self::ids($params, 'team'),
            statuses: self::statuses($params),
        );
    }

    /**
     * Every value of every parameter, in order: name => list of raw values.
     *
     * @return array<string, list<string>>
     */
    private static function parameters(string $queryString): array
    {
        $params = [];
        foreach (explode("&", $queryString) as $pair) {
            if ('' === $pair) {
                continue;
            }
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $name = preg_replace('/\[\]$/', '', urldecode($name));
            $params[$name][] = urldecode($value);
        }

        return $params;
    }

    /**
     * @param array<string, list<string>> $params
     *
     * @return list<int>
     *
     * @throws InvalidKanbanFilterException
     */
    private static function ids(array $params, string $name): array
    {
        $ids = [];
        foreach (self::values($params, $name) as $value) {
            if (1 !== preg_match('/^\d{1,18}$/', $value)) {
                throw new InvalidKanbanFilterException(\sprintf('The "%s" filter must contain integer ids.', $name));
            }
            $ids[] = (int) $value;
        }

        return $ids;
    }

    /**
     * @param array<string, list<string>> $params
     *
     * @return list<TaskStatus>
     *
     * @throws InvalidKanbanFilterException
     */
    private static function statuses(array $params): array
    {
        $statuses = [];
        foreach (self::values($params, 'status') as $value) {
            $status = TaskStatus::tryFrom($value);
            if (null === $status) {
                throw new InvalidKanbanFilterException('The "status" filter must be todo, in_progress or done.');
            }
            $statuses[] = $status;
        }

        return $statuses;
    }

    /**
     * @param array<string, list<string>> $params
     *
     * @return list<string>
     *
     * @throws InvalidKanbanFilterException
     */
    private static function values(array $params, string $name): array
    {
        $values = $params[$name] ?? [];
        foreach ($values as $value) {
            if ('' === $value) {
                throw new InvalidKanbanFilterException(\sprintf('The "%s" filter must not be empty.', $name));
            }
        }

        return $values;
    }
}
