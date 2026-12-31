<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Service;

use Mcp\Exception\ClientException;
use Mcp\Schema\Elicitation\BooleanSchemaDefinition;
use Mcp\Schema\Elicitation\ElicitationSchema;
use Mcp\Server\RequestContext;

/**
 * A form with one box that the client shows to the user (MCP elicitation).
 * The user answers it, not the model.
 *
 * In a session, the call stays open until the answer. From protocol
 * 2026-07-28 on, the form ends the call and the client sends the same call
 * again with the answer, so the tool runs twice. The name of the form ties
 * the answer to what the user saw.
 */
final class ConfirmationForm
{
    private const BOX = 'confirm';

    /**
     * Tells whether the client can show a form.
     *
     * @param RequestContext $context the request
     *
     * @return bool true when it can
     */
    public function isSupported(RequestContext $context): bool
    {
        return $context->getClientGateway()->supportsElicitation();
    }

    /**
     * Tells whether the client sent the call again after a form.
     *
     * @param RequestContext $context the request
     *
     * @return bool true for the second call
     */
    public function isAnswered(RequestContext $context): bool
    {
        return null !== $context->getInputContext();
    }

    /**
     * Tells whether an answer in the request belongs to another form than this one.
     *
     * @param RequestContext $context the request
     * @param string         $name    the name of this form
     *
     * @return bool true when the user saw something else
     */
    public function isOutdated(RequestContext $context, string $name): bool
    {
        return $this->isAnswered($context) && !$context->getInputContext()->has($name);
    }

    /**
     * Shows the form and waits for the answer.
     *
     * @param RequestContext $context the request
     * @param string         $name    names the form, different for everything else the user could confirm
     * @param string         $message what the user confirms
     * @param string         $label   the text next to the box
     *
     * @return bool true when the user ticked the box and sent the form
     */
    public function isConfirmed(RequestContext $context, string $name, string $message, string $label): bool
    {
        $box = new BooleanSchemaDefinition($label, 'Nothing happens without this tick.');
        try {
            $answer = $context->getClientGateway()->elicit($message, new ElicitationSchema([self::BOX => $box]), key: $name);
        } catch (ClientException) {
            return false;
        }

        return $answer->isAccepted() && true === ($answer->content[self::BOX] ?? null);
    }
}
