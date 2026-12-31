<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Handler;

use Mcp\Capability\RegistryInterface;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\ListToolsRequest;
use Mcp\Schema\Result\ListToolsResult;
use Mcp\Schema\Tool;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\RequestContext;
use Mcp\Server\Session\SessionInterface;
use MauticPlugin\KopexaMcpBundle\Service\McpUserContext;
use MauticPlugin\KopexaMcpBundle\Service\ToolGroups;

/**
 * Lists the tools the signed-in user may use, all on one page, because not every client follows nextCursor.
 *
 * @implements RequestHandlerInterface<ListToolsResult>
 */
final class ToolListHandler implements RequestHandlerInterface
{
    /**
     * Takes the tools and what decides who may use them.
     *
     * @param RegistryInterface $registry   all tools
     * @param ToolGroups        $toolGroups the group of each tool
     * @param McpUserContext    $auth       the signed-in user
     */
    public function __construct(
        private readonly RegistryInterface $registry,
        private readonly ToolGroups $toolGroups,
        private readonly McpUserContext $auth,
    ) {
    }

    /**
     * Tells whether this handler answers a request.
     *
     * @param Request $request the request
     *
     * @return bool true for tools/list
     */
    public function supports(Request $request): bool
    {
        return $request instanceof ListToolsRequest;
    }

    /**
     * Answers tools/list.
     *
     * @param Request          $request the request
     * @param SessionInterface $session its session
     *
     * @return Response<ListToolsResult>|Error the tools, or an error when the user is disabled
     */
    public function handle(Request $request, SessionInterface $session): Response|Error
    {
        $context = new RequestContext($session, $request);
        try {
            $tools = array_filter(
                $this->registry->getTools()->references,
                fn (Tool $tool): bool => $this->auth->canUseToolGroup($context, $this->toolGroups->toolGroup($tool->name))
            );
        } catch (ToolCallException $e) {
            return Error::forInvalidRequest($e->getMessage(), $request->getId());
        }

        return new Response($request->getId(), new ListToolsResult($tools));
    }
}
