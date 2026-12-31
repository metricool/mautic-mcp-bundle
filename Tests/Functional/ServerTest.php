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
        self::assertStringNotContainsString('Switched off', self::mcp(self::WRITE)->instructions);
    }

    /** The tools of a group that is not in the setting are gone for everybody, and the instructions name the group. */
    public function testToolGroupsCanBeSwitchedOff(): void
    {
        self::mautic()->setParameters(['kopexa_mcp_tool_groups' => ['emails', 'segments']]);
        try {
            $client = self::mcp(self::WRITE);
            $tools  = array_column($client->toolList()['tools'], 'name');
            $error  = $client->error('search_contacts');
        } finally {
            self::mautic()->setParameters(['kopexa_mcp_tool_groups' => []]);
        }

        self::assertEqualsCanonicalizing([
            'list_emails', 'get_email', 'list_email_topics', 'get_email_stats', 'list_email_layouts', 'create_email_from_layout',
            'update_email_layout', 'send_test_email', 'publish_email', 'delete_email', 'create_email_draft', 'update_email',
            'list_segments', 'create_segment', 'update_segment', 'list_segment_filter_fields',
        ], $tools);
        self::assertSame('The tools for contacts are switched off on this Mautic instance.', $error);
        self::assertStringContainsString('Switched off on this Mautic instance: contacts, campaigns, points, stages, projects.', $client->instructions);
    }
}
