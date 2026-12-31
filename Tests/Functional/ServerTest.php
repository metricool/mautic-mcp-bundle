<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

/**
 * The MCP endpoint: discovery, rejected requests, the session and the tool list.
 */
final class ServerTest extends FunctionalTestCase
{
    /** The protected resource metadata (RFC 9728) names the endpoint and the authorization server. */
    public function testProtectedResourceMetadata(): void
    {
        $baseUrl  = self::mautic()->baseUrl;
        $metadata = self::mautic()->http->request('GET', $baseUrl.'/.well-known/oauth-protected-resource/mcp')->toArray();

        self::assertSame($baseUrl.'/mcp', $metadata['resource']);
        self::assertSame([$baseUrl], $metadata['authorization_servers']);
    }

    /** A request without a token gets 401 and the address of the metadata. */
    public function testRequestWithoutTokenIsRejected(): void
    {
        $response = self::mautic()->http->request('POST', self::mautic()->baseUrl.'/mcp', ['json' => new \stdClass()]);

        self::assertSame(401, $response->getStatusCode());
        self::assertMatchesRegularExpression('/^Bearer.*resource_metadata=/', $response->getHeaders(false)['www-authenticate'][0]);
    }

    /** A forged token gets 401. */
    public function testForgedTokenIsRejected(): void
    {
        $response = self::mautic()->http->request('POST', self::mautic()->baseUrl.'/mcp', ['auth_bearer' => 'x.y.z', 'json' => new \stdClass()]);

        self::assertSame(401, $response->getStatusCode());
    }

    /** Initialize opens a session. */
    public function testInitialize(): void
    {
        self::assertSame('Mautic', self::mcp(self::WRITE)->serverInfo['name']);
        self::assertNotSame('', self::mcp(self::WRITE)->sessionId);
    }

    /** The tool list has every tool on one page. */
    public function testToolListIsOnOnePage(): void
    {
        $toolList = self::mcp(self::WRITE)->toolList();

        self::assertGreaterThanOrEqual(60, count($toolList['tools']));
        self::assertArrayNotHasKey('nextCursor', $toolList);
    }
}
