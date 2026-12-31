<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * OAuth scopes, the consent page and Mautic's roles.
 */
final class PermissionTest extends FunctionalTestCase
{
    /**
     * A tool without its scope gets 403, and the challenge names the scope.
     *
     * @param string               $tool         the tool
     * @param array<string, mixed> $arguments    its arguments
     * @param list<string>         $scopes       the scopes the client has
     * @param string               $missingScope the scope it needs
     */
    #[DataProvider('callsWithoutTheirScope')]
    public function testToolNeedsItsScope(string $tool, array $arguments, array $scopes, string $missingScope): void
    {
        $response = self::mcp($scopes)->call($tool, $arguments);

        self::assertSame(403, $response->status);
        self::assertStringContainsString('insufficient_scope', $response->authenticate);
        self::assertMatchesRegularExpression('/scope="[^"]*'.preg_quote($missingScope, '/').'[ "]/', $response->authenticate);
    }

    /**
     * Returns one call per scope and kind of tool.
     *
     * @return array<string, array{string, array<string, mixed>, list<string>, string}> the calls
     */
    public static function callsWithoutTheirScope(): array
    {
        return [
            'create_email_draft'    => ['create_email_draft', ['name' => 'x', 'subject' => 'x', 'html' => '<p>x</p>'], self::READ, 'mcp:write'],
            'update_email'          => ['update_email', ['id' => 1, 'name' => 'x'], self::READ, 'mcp:write'],
            'upsert_contacts'       => ['upsert_contacts', ['contacts' => [['email' => 'nope@example.com']]], self::WRITE, 'mcp:contacts:write'],
            'adjust_contact_points' => ['adjust_contact_points', ['contactId' => 1, 'points' => 60], self::WRITE, 'mcp:contacts:write'],
            'publish_email'         => ['publish_email', ['id' => 1], self::WRITE, 'mcp:emails:publish'],
            'delete_email'          => ['delete_email', ['id' => 1], self::WRITE, 'mcp:emails:delete'],
        ];
    }

    /** The challenge for a read-only client names all regular scopes. */
    public function testChallengeNamesAllRegularScopes(): void
    {
        $response = self::mcp(self::READ)->call('create_email_draft', ['name' => 'x', 'subject' => 'x', 'html' => '<p>x</p>']);

        self::assertStringContainsString('scope="mcp:read mcp:write mcp:contacts:write"', $response->authenticate);
    }

    /** Reading works with the read scope alone. */
    public function testReadToolWorksWithReadScope(): void
    {
        self::createEmailDraft(['name' => 'Readable draft']);

        self::assertGreaterThanOrEqual(1, self::mcp(self::READ)->data('list_emails', ['search' => 'Readable draft'])['total']);
    }

    /** The consent page does not tick publishing and deleting. */
    public function testPublishAndDeleteAreNotTicked(): void
    {
        $page = self::signIn()->consentPage(self::EMAILS_LIVE);

        foreach (['mcp:emails:publish', 'mcp:emails:delete'] as $scope) {
            $checkbox = $page->filter(sprintf('input[type="checkbox"][value="%s"]', $scope));
            self::assertCount(1, $checkbox);
            self::assertNull($checkbox->attr('checked'));
        }
    }

    /** The consent page shows the scopes in groups. */
    public function testConsentPageGroupsTheScopes(): void
    {
        $page = self::signIn()->consentPage(self::EMAILS_LIVE);

        self::assertSame(['Read', 'Edit', 'Live: sends or deletes'], $page->filter('h2')->each(static fn ($heading): string => $heading->text()));
    }

    /** A user sees and changes only what the Mautic role allows. */
    public function testToolsFollowTheRoleOfTheUser(): void
    {
        $roleId = self::mautic()->api('POST', 'roles/new', [
            'name'           => 'AI Editor',
            'isAdmin'        => 0,
            'rawPermissions' => ['email:emails' => ['viewown', 'create', 'editown']],
        ])['role']['id'];
        $password = 'Ai-Ed1tor-Passw0rd!';
        self::mautic()->api('POST', 'users/new', [
            'username'      => 'ai-editor',
            'firstName'     => 'AI',
            'lastName'      => 'Editor',
            'email'         => 'ai-editor@example.com',
            'role'          => $roleId,
            'plainPassword' => ['password' => $password, 'confirm' => $password],
        ]);
        $editor = new McpClient(self::mautic()->http, self::mautic()->baseUrl, (new SignIn(self::mautic(), 'ai-editor', $password))->accessToken(self::WRITE));

        self::assertStringContainsString('role does not allow', $editor->error('search_contacts', ['search' => 'bounce']));
        self::assertFalse($editor->data('create_email_draft', ['name' => 'Editor draft', 'subject' => 'x', 'html' => '<p>x</p>'])['published']);
    }

    /**
     * Signs the administrator in with a new client.
     *
     * @return SignIn the signed-in browser
     */
    private static function signIn(): SignIn
    {
        return new SignIn(self::mautic(), MauticInstallation::ADMIN_USERNAME, MauticInstallation::ADMIN_PASSWORD);
    }
}
