<?php

namespace App\Tests\Integration\Documentation;

use Mcp\Capability\Attribute\McpTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * TASK 077: the developer documentation covers every endpoint of the JSON API and every MCP tool.
 *
 * Contract:
 * - docs/api.md lists each route of the router whose path starts with /api, as a table cell
 *   "`METHOD /api/path`" (path with its {placeholders}, exactly as the router declares it).
 * - docs/api.md documents the shared conventions: IDs, UTC dates, TipTap rich text, error bodies.
 * - docs/mcp.md has a "### `name`" section for each class of App\Mcp whose method carries the
 *   #[McpTool] attribute, with the tool name as declared by the attribute.
 *
 * A new endpoint or tool without documentation makes this test fail: document it, do not edit the test.
 */
final class ApiDocumentationTest extends KernelTestCase
{
    private const API_DOC = __DIR__ . '/../../../docs/api.md';
    private const MCP_DOC = __DIR__ . '/../../../docs/mcp.md';
    private const MCP_SOURCE_DIR = __DIR__ . '/../../../src/Mcp';

    public function testEveryApiRouteIsDocumented(): void
    {
        self::bootKernel();
        $router = static::getContainer()->get(RouterInterface::class);
        $doc = $this->readDoc(self::API_DOC);

        $undocumented = [];
        $apiRoutes = 0;
        foreach ($router->getRouteCollection() as $name => $route) {
            $path = $route->getPath();
            if (!str_starts_with($path, '/api/')) {
                continue;
            }

            $methods = $route->getMethods() ?: ['GET'];
            foreach ($methods as $method) {
                ++$apiRoutes;
                $entry = sprintf('`%s %s`', $method, $path);
                if (!str_contains($doc, $entry)) {
                    $undocumented[] = sprintf('%s (%s)', $entry, $name);
                }
            }
        }

        self::assertGreaterThan(0, $apiRoutes, 'The router exposes no /api route.');
        self::assertSame([], $undocumented, 'API routes missing from docs/api.md:' . "\n" . implode("\n", $undocumented));
    }

    public function testApiConventionsAreDocumented(): void
    {
        $doc = $this->readDoc(self::API_DOC);

        foreach (['IDs', 'UTC', 'TipTap', 'RichTextValidator', '422', '401', '403', '404'] as $keyword) {
            self::assertStringContainsString($keyword, $doc, sprintf('docs/api.md does not mention "%s".', $keyword));
        }
    }

    public function testEveryMcpToolIsDocumented(): void
    {
        $doc = $this->readDoc(self::MCP_DOC);

        $tools = [];
        foreach (glob(self::MCP_SOURCE_DIR . '/*.php') ?: [] as $file) {
            $class = 'App\\Mcp\\' . basename($file, '.php');
            self::assertTrue(class_exists($class), sprintf('%s cannot be autoloaded.', $class));

            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                foreach ($method->getAttributes(McpTool::class) as $attribute) {
                    $tools[] = $attribute->newInstance()->name;
                }
            }
        }

        self::assertNotEmpty($tools, 'No #[McpTool] found in src/Mcp.');

        $undocumented = array_filter($tools, static fn (string $name): bool => !str_contains($doc, sprintf("### `%s`", $name)));
        self::assertSame([], array_values($undocumented), 'MCP tools missing from docs/mcp.md.');
    }

    private function readDoc(string $path): string
    {
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
