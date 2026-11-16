<?php

namespace App\DependencyInjection\Compiler;

use App\Profiler\NotMcpRequestMatcher;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * TASK 173: framework.profiler has no request_matcher option, so the matcher of the
 * profiler listener (its third argument, null by default) is set here. The listener only
 * exists where the profiler is enabled (dev, test), never in prod: /mcp requests are then
 * not profiled, so "Authorization: Bearer <MCP token>" is never stored.
 */
final class ExcludeMcpFromProfilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('profiler_listener')) {
            return;
        }

        $container->setDefinition(NotMcpRequestMatcher::class, new Definition(NotMcpRequestMatcher::class));
        $container->getDefinition('profiler_listener')->replaceArgument(2, new Reference(NotMcpRequestMatcher::class));
    }
}
