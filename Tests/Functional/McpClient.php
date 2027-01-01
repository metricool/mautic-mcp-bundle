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
    private const PROTOCOL_VERSION           = '2025-06-18';
    private const STATELESS_PROTOCOL_VERSION = '2026-07-28';
    private const CLIENT_INFO                = ['name' => 'functional', 'version' => '1'];

    /** @var array<string, mixed> */
    public readonly array $serverInfo;
    public readonly string $instructions;
    public readonly string $sessionId;

    /**
     * Opens a session.
     *
     * @param HttpClientInterface   $http         the HTTP client
     * @param string                $baseUrl      the address of Mautic
     * @param string                $accessToken  the token of the signed-in user
     * @param array<string, object> $capabilities what the client can do in the session, such as showing forms ("elicitation")
     */
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $baseUrl,
        private readonly string $accessToken,
        array $capabilities = [],
    ) {
        $response = $this->send('initialize', [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities'    => (object) $capabilities,
            'clientInfo'      => self::CLIENT_INFO,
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
        return self::toolResponse($this->send('tools/call', ['name' => $tool, 'arguments' => (object) $arguments]));
    }

    /**
     * Calls a tool without a session, as a client that shows forms. The server ends the call with its form, and the client
     * sends the same call again with the answer.
     *
     * @param string                              $tool      the name of the tool
     * @param array<string, mixed>                $arguments its arguments
     * @param array<string, array<string, mixed>> $answers   the answers to the forms of the call before, by the name of the form
     *
     * @return ToolResponse the answer, with the forms the server asks to show
     */
    public function callWithForms(string $tool, array $arguments, array $answers = []): ToolResponse
    {
        return self::toolResponse($this->http->request('POST', $this->baseUrl.'/mcp', [
            'headers' => [
                'Accept'               => 'application/json, text/event-stream',
                'Authorization'        => 'Bearer '.$this->accessToken,
                'MCP-Protocol-Version' => self::STATELESS_PROTOCOL_VERSION,
                'Mcp-Method'           => 'tools/call',
                'Mcp-Name'             => $tool,
            ],
            'json' => ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
                'name'      => $tool,
                'arguments' => (object) $arguments,
                '_meta'     => [
                    'io.modelcontextprotocol/protocolVersion'    => self::STATELESS_PROTOCOL_VERSION,
                    'io.modelcontextprotocol/clientCapabilities' => ['elicitation' => new \stdClass()],
                    'io.modelcontextprotocol/clientInfo'         => self::CLIENT_INFO,
                ],
            ] + ([] === $answers ? [] : ['inputResponses' => $answers])],
        ]));
    }

    /**
     * Calls a tool in the session and answers its form while the call is open.
     *
     * @param string                                              $tool      the name of the tool
     * @param array<string, mixed>                                $arguments its arguments
     * @param callable(array<string, mixed>): array<string, mixed> $answer    gets the form and returns the "result" or the "error" to answer with
     *
     * @return ToolResponse the answer of the tool
     *
     * @throws \RuntimeException when the call shows no form
     */
    public function callWithOpenForm(string $tool, array $arguments, callable $answer): ToolResponse
    {
        $response   = $this->send('tools/call', ['name' => $tool, 'arguments' => (object) $arguments]);
        $events     = '';
        $isAnswered = false;
        foreach ($this->http->stream($response) as $chunk) {
            $events .= $chunk->getContent();
            if (!$isAnswered && 1 === preg_match('/^data: (.*"method":"elicitation.*)\n/m', $events, $event)) {
                $isAnswered = true;
                $request    = json_decode($event[1], true, 512, JSON_THROW_ON_ERROR);
                $this->http->request('POST', $this->baseUrl.'/mcp', [
                    'headers' => $this->headers(),
                    'json'    => ['jsonrpc' => '2.0', 'id' => $request['id']] + $answer($request['params']),
                ])->getStatusCode();
            }
        }
        if (!$isAnswered) {
            throw new \RuntimeException('The tool call shows no form: '.$events);
        }

        return self::toolResponse($response);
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
     * Returns the answer to a tool call.
     *
     * @param ResponseInterface $response the HTTP response
     *
     * @return ToolResponse the answer, also when the call is rejected
     */
    private static function toolResponse(ResponseInterface $response): ToolResponse
    {
        return new ToolResponse(
            $response->getStatusCode(),
            $response->getHeaders(false)['www-authenticate'][0] ?? '',
            self::message($response)
        );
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
