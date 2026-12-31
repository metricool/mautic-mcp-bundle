<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Handler;

use Mcp\Capability\Registry\ElementReference;
use Mcp\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Capability\Registry\ToolReference;
use Mcp\Server\RequestContext;
use MauticPlugin\KopexaMcpBundle\Service\McpUserContext;
use MauticPlugin\KopexaMcpBundle\Service\ToolGroups;

/**
 * Runs a tool only when the signed-in user may use its group. Every tool call passes here.
 */
final class ToolReferenceHandler implements ReferenceHandlerInterface
{
    /**
     * Takes the handler that runs the tools and what decides who may use them.
     *
     * @param ReferenceHandlerInterface $referenceHandler the handler of the MCP library
     * @param ToolGroups                $toolGroups       the group of each tool
     * @param McpUserContext            $auth             the signed-in user
     */
    public function __construct(
        private readonly ReferenceHandlerInterface $referenceHandler,
        private readonly ToolGroups $toolGroups,
        private readonly McpUserContext $auth,
    ) {
    }

    /**
     * Checks the group of the tool and runs it.
     *
     * @param ElementReference     $reference the tool
     * @param array<string, mixed> $arguments its arguments, with the session and the request
     *
     * @return mixed what the tool returns
     */
    public function handle(ElementReference $reference, array $arguments): mixed
    {
        if ($reference instanceof ToolReference) {
            $this->auth->requireToolGroup(
                new RequestContext($arguments['_session'], $arguments['_request']),
                $this->toolGroups->toolGroup($reference->tool->name)
            );
        }

        return $this->referenceHandler->handle($reference, $arguments);
    }
}
