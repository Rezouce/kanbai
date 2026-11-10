<?php

namespace App\Tests\Integration\Documentation;

use PHPUnit\Framework\TestCase;

/**
 * TASK 127: the decision on team deletion is documented with the endpoint that exposes it.
 *
 * The "### `GET /api/teams/management`" section of docs/api.md states that "delete" also requires
 * the team to have no task (a team without sprint but with tasks is not deletable but can be
 * archived). Only the presence of the rule is checked, not its wording.
 */
final class TeamManagementActionsDocumentationTest extends TestCase
{
    private const string API_DOC = __DIR__.'/../../../docs/api.md';

    public function testTheManagementSectionMentionsTheTaskRuleOfDeletion(): void
    {
        $doc = file_get_contents(self::API_DOC);
        self::assertIsString($doc, 'docs/api.md cannot be read.');

        $heading = '### `GET /api/teams/management`';
        $start = strpos($doc, $heading);
        self::assertNotFalse($start, 'docs/api.md has no section for GET /api/teams/management.');

        $end = strpos($doc, "\n### ", $start + \strlen($heading));
        $section = false === $end ? substr($doc, $start) : substr($doc, $start, $end - $start);

        self::assertMatchesRegularExpression('/\btasks?\b/i', $section, 'The GET /api/teams/management section must state the task rule of "delete".');
    }
}
