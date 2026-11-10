<?php

namespace App\Tests\Integration\Documentation;

use Mcp\Capability\Attribute\McpTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TASK 140: src/Mcp/README.md and docs/mcp.md document the same MCP tools, with the same
 * parameters and errors.
 *
 * The tools are read from the code: every class of src/Mcp/*.php is reflected and each
 * #[McpTool] attribute (on the class or on a method) gives a tool name; the parameters are those
 * of the PHP method carrying the attribute (the input schema is generated from them).
 *
 * - docs/mcp.md: one "### `tool_name`" section per tool (up to the next "##" or "###" heading).
 * - src/Mcp/README.md: one "- `tool_name` (`ClassName`, ...)" bullet per tool (up to the next
 *   top-level bullet).
 *
 * Checks: every tool has an entry in both documents and no document lists an unknown tool; every
 * parameter is named (in backticks) in both entries; the documented error texts (backticked
 * sentences such as `Task not found.`) are identical in both entries.
 */
final class McpToolsDocumentationTest extends TestCase
{
    private const string MCP_DIR = __DIR__.'/../../../src/Mcp';
    private const string README = self::MCP_DIR.'/README.md';
    private const string MCP_DOC = __DIR__.'/../../../docs/mcp.md';

    public function testTheCodeDeclaresMcpTools(): void
    {
        self::assertNotEmpty(self::tools(), 'No #[McpTool] found in src/Mcp/*.php.');
        self::assertArrayHasKey('get_attachment', self::tools());
    }

    public function testTheReadmeListsExactlyTheToolsOfTheCode(): void
    {
        $documented = array_keys(self::readmeEntries());
        $declared = array_keys(self::tools());
        sort($documented);
        sort($declared);

        self::assertSame($declared, $documented, 'src/Mcp/README.md must list every MCP tool of src/Mcp/*.php, and only them.');
    }

    public function testTheMcpDocListsExactlyTheToolsOfTheCode(): void
    {
        $documented = array_keys(self::docEntries());
        $declared = array_keys(self::tools());
        sort($documented);
        sort($declared);

        self::assertSame($declared, $documented, 'docs/mcp.md must have a "### `tool`" section for every MCP tool of src/Mcp/*.php, and only them.');
    }

    /**
     * @param list<string> $parameters
     */
    #[DataProvider('toolProvider')]
    public function testBothDocumentsNameEveryParameterOfTheTool(string $tool, array $parameters): void
    {
        $readme = self::readmeEntries()[$tool] ?? null;
        $doc = self::docEntries()[$tool] ?? null;
        self::assertNotNull($readme, \sprintf('src/Mcp/README.md does not document `%s`.', $tool));
        self::assertNotNull($doc, \sprintf('docs/mcp.md does not document `%s`.', $tool));

        self::assertSame($parameters, self::mentionedParameters($readme, $parameters), \sprintf('src/Mcp/README.md must name every parameter of `%s`.', $tool));
        self::assertSame($parameters, self::mentionedParameters($doc, $parameters), \sprintf('docs/mcp.md must name every parameter of `%s`.', $tool));
    }

    /**
     * @param list<string> $parameters
     */
    #[DataProvider('toolProvider')]
    public function testBothDocumentsListTheSameErrorsForTheTool(string $tool, array $parameters): void
    {
        $readme = self::readmeEntries()[$tool] ?? null;
        $doc = self::docEntries()[$tool] ?? null;
        self::assertNotNull($readme, \sprintf('src/Mcp/README.md does not document `%s`.', $tool));
        self::assertNotNull($doc, \sprintf('docs/mcp.md does not document `%s`.', $tool));

        self::assertSame(self::errors($doc), self::errors($readme), \sprintf('The errors of `%s` must be the same in src/Mcp/README.md and docs/mcp.md.', $tool));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function toolProvider(): iterable
    {
        foreach (self::tools() as $tool => $parameters) {
            yield $tool => [$tool, $parameters];
        }
    }

    /**
     * @return array<string, list<string>> tool name => parameter names, in declaration order
     */
    private static function tools(): array
    {
        $tools = [];
        foreach (glob(self::MCP_DIR.'/*.php') ?: [] as $file) {
            $class = 'App\\Mcp\\'.basename($file, '.php');
            if (!class_exists($class)) {
                continue;
            }
            $reflection = new \ReflectionClass($class);

            foreach ($reflection->getAttributes(McpTool::class) as $attribute) {
                $method = $reflection->hasMethod('__invoke') ? $reflection->getMethod('__invoke') : null;
                $tools[self::toolName($attribute, $method)] = self::parameterNames($method);
            }
            foreach ($reflection->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                foreach ($method->getAttributes(McpTool::class) as $attribute) {
                    $tools[self::toolName($attribute, $method)] = self::parameterNames($method);
                }
            }
        }
        ksort($tools);

        return $tools;
    }

    /**
     * @param \ReflectionAttribute<McpTool> $attribute
     */
    private static function toolName(\ReflectionAttribute $attribute, ?\ReflectionMethod $method): string
    {
        $name = $attribute->newInstance()->name;
        if (null !== $name && '' !== $name) {
            return $name;
        }
        self::assertNotNull($method, 'An #[McpTool] without name must be on a method.');

        return $method->getName();
    }

    /**
     * @return list<string>
     */
    private static function parameterNames(?\ReflectionMethod $method): array
    {
        if (null === $method) {
            return [];
        }

        return array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), $method->getParameters());
    }

    /**
     * @return array<string, string> tool name => text of its "### `tool`" section in docs/mcp.md
     */
    private static function docEntries(): array
    {
        $doc = self::read(self::MCP_DOC);
        preg_match_all('/^### `([a-z_]+)`[ \t]*$(.*?)(?=^##[ #]|\z)/ms', $doc, $matches, \PREG_SET_ORDER);

        $entries = [];
        foreach ($matches as $match) {
            $entries[$match[1]] = $match[2];
        }

        return $entries;
    }

    /**
     * @return array<string, string> tool name => text of its "- `tool` (`Class`" bullet in src/Mcp/README.md
     */
    private static function readmeEntries(): array
    {
        $readme = self::read(self::README);
        preg_match_all('/^- `([a-z_]+)` \(`[A-Za-z]+`(.*?)(?=^- |^#|\z)/ms', $readme, $matches, \PREG_SET_ORDER);

        $entries = [];
        foreach ($matches as $match) {
            $entries[$match[1]] = $match[2];
        }

        return $entries;
    }

    /**
     * @param list<string> $parameters
     *
     * @return list<string> the parameters named in backticks in the text, in declaration order
     */
    private static function mentionedParameters(string $text, array $parameters): array
    {
        return array_values(array_filter(
            $parameters,
            static fn (string $parameter): bool => str_contains($text, '`'.$parameter.'`'),
        ));
    }

    /**
     * @return list<string> the backticked error sentences of the text (e.g. `Task not found.`), sorted, unique
     */
    private static function errors(string $text): array
    {
        preg_match_all('/`([A-Z][^`]*\.)`/', $text, $matches);
        $errors = array_values(array_unique($matches[1]));
        sort($errors);

        return $errors;
    }

    private static function read(string $path): string
    {
        $content = file_get_contents($path);
        self::assertIsString($content, \sprintf('%s cannot be read.', $path));

        return str_replace("\r\n", "\n", $content);
    }
}
