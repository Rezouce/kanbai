<?php

namespace App\Profiler;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Profiler request matcher (TASK 173): everything is profiled except the MCP endpoint,
 * whose requests carry the personal MCP token in the Authorization header.
 */
final class NotMcpRequestMatcher implements RequestMatcherInterface
{
    public function matches(Request $request): bool
    {
        $path = $request->getPathInfo();

        return '/mcp' !== $path && !str_starts_with($path, '/mcp/');
    }
}
