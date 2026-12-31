<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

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
        $editor = self::mcpWithRole(['kopexa_mcp:tools' => ['emails', 'contacts'], 'email:emails' => ['viewown', 'create', 'editown']], self::WRITE);

        self::assertStringContainsString('role does not allow this (lead:leads:viewown', $editor->error('search_contacts', ['search' => 'bounce']));
        self::assertFalse($editor->data('create_email_draft', ['name' => 'Editor draft', 'subject' => 'x', 'html' => '<p>x</p>'])['published']);
    }

    /** A user gets only the groups of tools ticked in the Mautic role, whatever else the role allows. */
    public function testRoleGetsOnlyItsToolGroups(): void
    {
        $client = self::mcpWithRole(['kopexa_mcp:tools' => ['stages'], 'stage:stages' => ['full'], 'lead:leads' => ['full']], self::WRITE);

        self::assertEqualsCanonicalizing(['list_stages', 'create_stage', 'update_stage'], array_column($client->toolList()['tools'], 'name'));
        self::assertArrayHasKey('stages', $client->data('list_stages'));
        self::assertSame('Your Mautic role does not allow the tools for contacts.', $client->error('search_contacts'));
    }

    /** A role without a ticked group gets no tools. */
    public function testRoleWithoutToolGroupsGetsNoTools(): void
    {
        $client = self::mcpWithRole(['email:emails' => ['full']], self::WRITE);

        self::assertSame([], $client->toolList()['tools']);
        self::assertSame('Your Mautic role does not allow the tools for emails.', $client->error('list_emails'));
    }

    /** A role with every group ticked gets the same tools as an administrator. */
    public function testRoleWithAllToolGroupsGetsAllTools(): void
    {
        $client = self::mcpWithRole(['kopexa_mcp:tools' => ['emails', 'segments', 'contacts', 'campaigns', 'points', 'stages', 'projects']], self::WRITE);

        self::assertSame(self::mcp(self::WRITE)->toolList(), $client->toolList());
    }

    /** A disabled user gets no tools, also while the token still works. */
    public function testDisabledUserGetsNoTools(): void
    {
        $client = self::mcpWithRole(['kopexa_mcp:tools' => ['stages'], 'stage:stages' => ['full']], self::WRITE);
        self::mautic()->execute('UPDATE users SET is_published = 0 WHERE id = ?', self::mautic()->value('SELECT MAX(id) FROM users'));

        self::assertSame('The Mautic user of this access token does not exist or is disabled.', $client->toolListError());
        self::assertSame('The Mautic user of this access token does not exist or is disabled.', $client->error('list_stages'));
    }

    /** Without the contact tools, the other tools of a role leave contacts and companies out too. */
    public function testRoleWithoutContactToolsSeesNoContacts(): void
    {
        $client = self::mcpWithRole([
            'kopexa_mcp:tools' => ['emails', 'projects'],
            'email:emails'     => ['full'],
            'lead:leads'       => ['full'],
            'project:project'  => ['full'],
        ], self::WRITE);
        $testEmail = [
            'id'               => self::createEmailDraft(['name' => 'Test email of a role']),
            'previewContactId' => self::createContact(['email' => 'role-preview@example.com']),
        ];

        self::assertSame('Your Mautic role does not allow the tools for contacts.', $client->error('send_test_email', $testEmail));
        self::assertNotContains('company', $client->data('list_projects')['item_types']);
        self::assertContains('company', self::mcp(self::WRITE)->data('list_projects')['item_types']);
    }

    /** The role page has a box for each group of tools this Mautic offers. */
    public function testRolePageShowsTheToolGroups(): void
    {
        $path = '/s/roles/edit/'.self::createRole(['kopexa_mcp:tools' => ['segments']]);
        self::assertSame(['emails' => false, 'segments' => true, 'contacts' => false, 'campaigns' => false, 'points' => false, 'stages' => false, 'projects' => false], self::toolGroupBoxes($path));

        self::mautic()->setParameters(['kopexa_mcp_tool_groups' => ['emails', 'segments']]);
        try {
            $boxes = self::toolGroupBoxes($path);
        } finally {
            self::mautic()->setParameters(['kopexa_mcp_tool_groups' => []]);
        }

        self::assertSame(['emails' => false, 'segments' => true], $boxes);
    }

    /** Boxes saved on the role page count at the next request of a client, without a new sign-in. */
    public function testSavedRolePageChangesTheTools(): void
    {
        $client = self::mcpWithRole(['stage:stages' => ['full']], self::WRITE);
        $path   = '/s/roles/edit/'.self::mautic()->value('SELECT MAX(id) FROM roles');

        self::saveToolGroups($path, ['stages']);
        self::assertSame(['stages'], array_keys(self::toolGroupBoxes($path), true, true));
        self::assertEqualsCanonicalizing(['list_stages', 'create_stage', 'update_stage'], array_column($client->toolList()['tools'], 'name'));
        self::assertArrayHasKey('stages', $client->data('list_stages'));

        self::saveToolGroups($path, []);
        self::assertSame([], array_keys(self::toolGroupBoxes($path), true, true));
        self::assertSame([], $client->toolList()['tools']);
        self::assertSame('Your Mautic role does not allow the tools for stages.', $client->error('list_stages'));
    }

    /**
     * Saves the page of a role with these groups of tools ticked.
     *
     * @param string       $path   the path of the page
     * @param list<string> $groups the groups to tick, the others are unticked
     */
    private static function saveToolGroups(string $path, array $groups): void
    {
        $browser = self::signIn();
        $form    = $browser->page($path)->selectButton('role[buttons][save]')->form();
        foreach ($form['role[permissions][kopexa_mcp:tools]'] as $checkbox) {
            in_array($checkbox->availableOptionValues()[0], $groups, true) ? $checkbox->tick() : $checkbox->untick();
        }
        $browser->submit($form);
    }

    /**
     * Returns the boxes for the groups of tools on the page of a role.
     *
     * @param string $path the path of the page
     *
     * @return array<string, bool> whether each box is ticked, by group
     */
    private static function toolGroupBoxes(string $path): array
    {
        $boxes = self::signIn()->page($path)->filter('input[name="role[permissions][kopexa_mcp:tools][]"]');

        return array_column($boxes->each(static fn (Crawler $box): array => [$box->attr('value'), null !== $box->attr('checked')]), 1, 0);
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
