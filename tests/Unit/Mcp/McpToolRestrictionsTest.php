<?php

namespace App\Tests\Unit\Mcp;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TASK 108 (TASK 073 DoD "restrictions MCP"): unit tests of the MCP tool surface, read from the
 * #[McpTool] / #[Schema] attributes of the classes of src/Mcp, without booting the kernel.
 * The end-to-end behaviour stays covered by tests/Functional/Mcp/ForbiddenOperationsTest.
 *
 * - The tools are exactly the documented ones (docs/mcp.md), one per class, on __invoke().
 * - No tool name is a forbidden operation (title/description/DoD/story points/project/team/type
 *   edition, assignment, approval, withdrawal, block/unblock, deletion/archiving, sprint
 *   operations, identity or token change).
 * - Every tool has a closed input schema (additionalProperties: false) and declares only its
 *   documented arguments: none of them carries an identity, a status, assignees, story points,
 *   an author or a creator.
 */
final class McpToolRestrictionsTest extends TestCase
{
    /** Documented tools and their arguments, in declaration order. */
    private const array EXPECTED_TOOLS = [
        'add_comment' => ['id', 'content', 'files'],
        'create_task' => ['title', 'teamId', 'typeId', 'projectId', 'dod', 'description', 'files'],
        'finish_task' => ['id'],
        'get_attachment' => ['id'],
        'get_task' => ['id'],
        'list_available_tasks' => [],
        'prepare_task_creation' => [],
        'start_task' => ['id'],
    ];

    /** Fragments that no tool name may contain. */
    private const array FORBIDDEN_NAME_FRAGMENTS = [
        'update', 'edit', 'rename', 'title', 'description', 'dod', 'story', 'point', 'project',
        'team', 'type', 'assign', 'approv', 'withdraw', 'block', 'delete', 'remove', 'archive',
        'close', 'sprint', 'developer', 'token', 'identity', 'status', 'reorder', 'move',
    ];

    /** Argument names that no tool may accept. */
    private const array FORBIDDEN_ARGUMENTS = [
        'developerId', 'developer', 'author', 'authorId', 'creator', 'creatorId', 'status',
        'assignees', 'assignee', 'storyPoints', 'projectName', 'anonymized', 'approvals', 'blocked',
        'archived', 'token',
    ];

    public function testToolsAreExactlyTheDocumentedSet(): void
    {
        $names = array_keys(self::tools());
        sort($names);

        self::assertSame(array_keys(self::EXPECTED_TOOLS), $names);
    }

    public function testEachToolIsDeclaredOnceOnInvoke(): void
    {
        foreach (self::toolClasses() as $class) {
            $declarations = 0;
            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                $count = \count($method->getAttributes(McpTool::class));
                if ($count > 0) {
                    self::assertSame('__invoke', $method->getName(), $class.': a tool must be declared on __invoke().');
                }
                $declarations += $count;
            }
            self::assertLessThanOrEqual(1, $declarations, $class.' declares several tools.');
        }
    }

    public function testNoToolNameIsAForbiddenOperation(): void
    {
        $allowed = ['create_task', 'prepare_task_creation'];

        foreach (array_keys(self::tools()) as $name) {
            foreach (self::FORBIDDEN_NAME_FRAGMENTS as $fragment) {
                if (\in_array($name, $allowed, true) && \in_array($fragment, ['title', 'description', 'dod'], true)) {
                    continue;
                }
                self::assertStringNotContainsString($fragment, $name, \sprintf('Tool "%s" looks like a forbidden operation.', $name));
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function toolNames(): iterable
    {
        foreach (array_keys(self::EXPECTED_TOOLS) as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('toolNames')]
    public function testInputSchemaIsClosed(string $name): void
    {
        $method = self::tools()[$name] ?? self::fail(\sprintf('Tool "%s" not found.', $name));

        $closed = false;
        foreach ($method->getAttributes(Schema::class) as $attribute) {
            $schema = $attribute->newInstance();
            if (false === $schema->additionalProperties) {
                $closed = true;
            }
        }

        self::assertTrue($closed, \sprintf('Tool "%s" must refuse unknown arguments (additionalProperties: false).', $name));
    }

    #[DataProvider('toolNames')]
    public function testToolDeclaresOnlyItsDocumentedArguments(string $name): void
    {
        $method = self::tools()[$name] ?? self::fail(\sprintf('Tool "%s" not found.', $name));
        $arguments = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $method->getParameters());

        self::assertSame(self::EXPECTED_TOOLS[$name], $arguments);
        self::assertSame([], array_values(array_intersect($arguments, self::FORBIDDEN_ARGUMENTS)));
    }

    public function testToolsThatTargetATaskRequireAnIntegerId(): void
    {
        foreach (['add_comment', 'finish_task', 'get_task', 'start_task'] as $name) {
            $id = self::tools()[$name]->getParameters()[0];
            self::assertSame('id', $id->getName());
            self::assertSame('int', (string) $id->getType(), $name.': id must be a required integer.');
            self::assertFalse($id->isOptional(), $name.': id must be required.');
        }
    }

    public function testCreateTaskRequiresADodAndAcceptsNoStoryPointsNorAssignees(): void
    {
        $parameters = [];
        foreach (self::tools()['create_task']->getParameters() as $parameter) {
            $parameters[$parameter->getName()] = $parameter;
        }

        self::assertFalse($parameters['dod']->isOptional(), 'The DoD is required.');
        self::assertFalse($parameters['dod']->allowsNull());
        self::assertTrue($parameters['description']->isOptional());
        self::assertArrayNotHasKey('storyPoints', $parameters);
        self::assertArrayNotHasKey('assignees', $parameters);
        self::assertArrayNotHasKey('projectName', $parameters);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @return array<string, \ReflectionMethod> tool name => method carrying #[McpTool]
     */
    private static function tools(): array
    {
        $tools = [];
        foreach (self::toolClasses() as $class) {
            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                foreach ($method->getAttributes(McpTool::class) as $attribute) {
                    $name = $attribute->newInstance()->name;
                    self::assertIsString($name, $class.': the tool name must be explicit.');
                    self::assertArrayNotHasKey($name, $tools, 'Duplicate tool '.$name);
                    $tools[$name] = $method;
                }
            }
        }

        return $tools;
    }

    /**
     * Every class of src/Mcp (one file per class, namespace App\Mcp).
     *
     * @return list<class-string>
     */
    private static function toolClasses(): array
    {
        $classes = [];
        foreach (glob(\dirname(__DIR__, 3).'/src/Mcp/*.php') ?: [] as $file) {
            $class = 'App\\Mcp\\'.basename($file, '.php');
            self::assertTrue(class_exists($class), $class.' must be autoloadable.');
            $classes[] = $class;
        }
        self::assertNotEmpty($classes);

        return $classes;
    }
}
