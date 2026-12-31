<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

/**
 * The answer to a tool call.
 */
final class ToolResponse
{
    /**
     * Keeps the parts of the answer the tests read.
     *
     * @param int                  $status       the HTTP status
     * @param string               $authenticate the WWW-Authenticate header, empty without one
     * @param array<string, mixed> $message      the JSON-RPC message
     */
    public function __construct(
        public readonly int $status,
        public readonly string $authenticate,
        private readonly array $message,
    ) {
    }

    /**
     * Returns the forms the server asks to show before it goes on.
     *
     * @return array<string, array<string, mixed>> the message and the fields of each form, by the name of the form
     *
     * @throws \RuntimeException when the call shows no form
     */
    public function forms(): array
    {
        if (!isset($this->message['result']['inputRequests'])) {
            throw new \RuntimeException('The tool call shows no form: '.json_encode($this->message));
        }

        return array_map(static fn (array $request): array => $request['params'], $this->message['result']['inputRequests']);
    }

    /**
     * Returns what the tool returned.
     *
     * @return array<string, mixed> the decoded data
     *
     * @throws \RuntimeException when the call failed
     */
    public function data(): array
    {
        if (!isset($this->message['result']) || ($this->message['result']['isError'] ?? false)) {
            throw new \RuntimeException('The tool call failed: '.json_encode($this->message));
        }

        return json_decode($this->message['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Returns the reason the tool, or the server for a tool it does not have, gave for rejecting the call.
     *
     * @return string the message
     *
     * @throws \RuntimeException when the call worked
     */
    public function error(): string
    {
        if (isset($this->message['error'])) {
            return $this->message['error']['message'];
        }
        if (!($this->message['result']['isError'] ?? false)) {
            throw new \RuntimeException('The tool did not reject the call: '.json_encode($this->message));
        }

        return $this->message['result']['content'][0]['text'];
    }
}
