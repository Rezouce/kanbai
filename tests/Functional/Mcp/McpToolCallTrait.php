<?php

namespace App\Tests\Functional\Mcp;

use App\Entity\Developer;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Calls the MCP server like a real agent (TASK 105 tests): JSON-RPC over POST /mcp with the
 * personal MCP token as Bearer token. The using class has a KernelBrowser $client and a string
 * $suffix (unique per test).
 *
 * @property KernelBrowser $client
 * @property string        $suffix
 */
trait McpToolCallTrait
{
    /**
     * Handshake (initialize, initialized notification), then the single tools/call.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed> the JSON-RPC message answering the call (id 2)
     */
    private function callTool(string $token, string $tool, array $arguments): array
    {
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];

        $this->sendMcp($this->rpcMessage(1, 'initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'kanbai-test', 'version' => '1.0.0'],
        ]), $headers);
        self::assertResponseIsSuccessful();

        $sessionId = $this->client->getResponse()->headers->get('Mcp-Session-Id');
        if (null !== $sessionId) {
            $headers['HTTP_MCP_SESSION_ID'] = $sessionId;
        }

        $this->sendMcp(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $headers);
        $this->sendMcp($this->rpcMessage(2, 'tools/call', [
            'name' => $tool,
            'arguments' => [] === $arguments ? new \stdClass() : $arguments,
        ]), $headers);

        foreach ($this->mcpResponseMessages() as $message) {
            if (($message['id'] ?? null) === 2) {
                return $message;
            }
        }

        self::fail('No JSON-RPC response with id 2.');
    }

    /**
     * Calls the tool and asserts its success; returns the structuredContent.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function callToolSuccessfully(string $token, string $tool, array $arguments): array
    {
        $message = $this->callTool($token, $tool, $arguments);

        self::assertArrayHasKey('result', $message, 'The tool call must succeed: '.json_encode($message));
        self::assertFalse($message['result']['isError'] ?? false, 'The tool must not report an error: '.json_encode($message));
        self::assertArrayHasKey('structuredContent', $message['result']);
        self::assertIsArray($message['result']['structuredContent']);

        return $message['result']['structuredContent'];
    }

    /**
     * A refusal is a JSON-RPC error or a tool error, without structuredContent.
     *
     * @param array<string, mixed> $message
     */
    private function assertRefused(array $message): void
    {
        $refused = \array_key_exists('error', $message) || true === ($message['result']['isError'] ?? false);

        self::assertTrue($refused, 'The call must be refused: '.json_encode($message));
        self::assertArrayNotHasKey('structuredContent', $message['result'] ?? []);
    }

    /**
     * A business refusal: a tool error (isError = true) with the given text.
     *
     * @param array<string, mixed> $message
     */
    private function assertToolRefused(array $message, string $reason): void
    {
        self::assertArrayHasKey('result', $message, 'A refusal is a tool error result, not a JSON-RPC error: '.json_encode($message));
        self::assertTrue($message['result']['isError'] ?? false, 'The refusal must be reported as a tool error.');
        self::assertSame($reason, $message['result']['content'][0]['text'] ?? null);
        self::assertArrayNotHasKey('structuredContent', $message['result']);
    }

    /**
     * @param array<string, mixed>|\stdClass $params
     *
     * @return array<string, mixed>
     */
    private function rpcMessage(int $id, string $method, array|\stdClass $params): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
    }

    /**
     * @param array<string, mixed>  $message
     * @param array<string, string> $server
     */
    private function sendMcp(array $message, array $server = []): void
    {
        $this->client->request(
            'POST',
            '/mcp',
            [],
            [],
            $server + [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json, text/event-stream',
            ],
            json_encode($message, \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function mcpResponseMessages(): array
    {
        $content = trim((string) $this->client->getResponse()->getContent());

        if (str_starts_with($content, '{')) {
            return [json_decode($content, true, 512, \JSON_THROW_ON_ERROR)];
        }

        $messages = [];
        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            if (str_starts_with($line, 'data:')) {
                $messages[] = json_decode(trim(substr($line, \strlen('data:'))), true, 512, \JSON_THROW_ON_ERROR);
            }
        }

        return $messages;
    }

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($this->suffix.'-'.$email, $name, 'S3cret-password!');
    }

    private function tokenOf(Developer $developer): string
    {
        /** @var McpTokenManager $tokens */
        $tokens = static::getContainer()->get(McpTokenManager::class);

        return $tokens->reveal($developer);
    }

    private function managed(Developer $developer): Developer
    {
        $managed = $this->entityManager()->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array<string, mixed>
     */
    private static function textDocument(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }
}
