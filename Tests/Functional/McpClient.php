<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * An MCP client on Streamable HTTP, with a session.
 */
final class McpClient
{
    private const PROTOCOL_VERSION = '2025-06-18';

    /** @var array<string, mixed> */
    public readonly array $serverInfo;
    public readonly string $instructions;
    public readonly string $sessionId;

    /**
     * Opens a session.
     *
     * @param HttpClientInterface $http        the HTTP client
     * @param string              $baseUrl     the address of Mautic
     * @param string              $accessToken the token of the signed-in user
     */
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $baseUrl,
        private readonly string $accessToken,
    ) {
        $response = $this->send('initialize', [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities'    => new \stdClass(),
            'clientInfo'      => ['name' => 'functional', 'version' => '1'],
        ]);
        $result             = self::message($response)['result'];
        $this->serverInfo   = $result['serverInfo'];
        $this->instructions = $result['instructions'];
        $this->sessionId    = $response->getHeaders()['mcp-session-id'][0];
        $this->http->request('POST', $this->baseUrl.'/mcp', [
            'headers' => $this->headers(),
            'json'    => ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        ])->getStatusCode();
    }

    /**
     * Returns the first page of the tool list.
     *
     * @return array<string, mixed> the result of tools/list
     */
    public function toolList(): array
    {
        return self::message($this->send('tools/list'))['result'];
    }

    /**
     * Returns the reason the server gave for not listing the tools.
     *
     * @return string the error message
     */
    public function toolListError(): string
    {
        return self::message($this->send('tools/list'))['error']['message'];
    }

    /**
     * Calls a tool.
     *
     * @param string               $tool      the name of the tool
     * @param array<string, mixed> $arguments its arguments
     *
     * @return ToolResponse the answer, also when the call is rejected
     */
    public function call(string $tool, array $arguments = []): ToolResponse
    {
        $response = $this->send('tools/call', ['name' => $tool, 'arguments' => (object) $arguments]);

        return new ToolResponse(
            $response->getStatusCode(),
            $response->getHeaders(false)['www-authenticate'][0] ?? '',
            self::message($response)
        );
    }

    /**
     * Calls a tool that has to work.
     *
     * @param string               $tool      the name of the tool
     * @param array<string, mixed> $arguments its arguments
     *
     * @return array<string, mixed> the data it returns
     */
    public function data(string $tool, array $arguments = []): array
    {
        return $this->call($tool, $arguments)->data();
    }

    /**
     * Calls a tool that has to reject the call.
     *
     * @param string               $tool      the name of the tool
     * @param array<string, mixed> $arguments its arguments
     *
     * @return string the error message
     */
    public function error(string $tool, array $arguments = []): string
    {
        return $this->call($tool, $arguments)->error();
    }

    /**
     * Sends a JSON-RPC request.
     *
     * @param string                    $method     the method
     * @param array<string, mixed>|null $parameters its parameters
     *
     * @return ResponseInterface the HTTP response
     */
    private function send(string $method, ?array $parameters = null): ResponseInterface
    {
        return $this->http->request('POST', $this->baseUrl.'/mcp', [
            'headers' => $this->headers(),
            'json'    => ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + (null === $parameters ? [] : ['params' => $parameters]),
        ]);
    }

    /**
     * Returns the headers of every request.
     *
     * @return array<string, string> the headers, with the session once it is open
     */
    private function headers(): array
    {
        return [
            'Accept'               => 'application/json, text/event-stream',
            'Authorization'        => 'Bearer '.$this->accessToken,
            'MCP-Protocol-Version' => self::PROTOCOL_VERSION,
        ] + (isset($this->sessionId) ? ['Mcp-Session-Id' => $this->sessionId] : []);
    }

    /**
     * Returns the JSON-RPC message of a response, plain or as an event stream.
     *
     * @param ResponseInterface $response the HTTP response
     *
     * @return array<string, mixed> the message, empty when the response has no body
     */
    private static function message(ResponseInterface $response): array
    {
        $body = $response->getContent(false);
        if ('' === $body) {
            return [];
        }
        if (str_starts_with($response->getHeaders(false)['content-type'][0] ?? '', 'text/event-stream')) {
            preg_match_all('/^data: (.*)$/m', $body, $events);
            $body = end($events[1]);
        }

        return json_decode((string) $body, true, 512, JSON_THROW_ON_ERROR);
    }
}
