<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\TestCase;

/**
 * Base of the tests that use the plugin over HTTP in a real Mautic.
 */
abstract class FunctionalTestCase extends TestCase
{
    protected const READ           = ['mcp:read'];
    protected const WRITE          = ['mcp:read', 'mcp:write'];
    protected const CONTACTS_WRITE = ['mcp:read', 'mcp:contacts:write'];
    protected const CAMPAIGNS_LIVE = ['mcp:read', 'mcp:write', 'mcp:campaigns:live'];
    protected const EMAILS_LIVE    = ['mcp:read', 'mcp:write', 'mcp:emails:publish', 'mcp:emails:delete'];

    /** The answer of a user who ticks the box of a form and sends it. */
    protected const CONFIRMATION = ['action' => 'accept', 'content' => ['confirm' => true]];

    /** Installs Mautic before the first test of the run. */
    public static function setUpBeforeClass(): void
    {
        MauticInstallation::instance();
    }

    /**
     * Returns the Mautic under test.
     *
     * @return MauticInstallation the running Mautic
     */
    protected static function mautic(): MauticInstallation
    {
        return MauticInstallation::instance();
    }

    /**
     * Returns an MCP client of the administrator.
     *
     * @param list<string> $scopes the scopes it has
     *
     * @return McpClient the client
     */
    protected static function mcp(array $scopes): McpClient
    {
        return self::mautic()->mcpClient($scopes);
    }

    /**
     * Returns a client with a session that shows forms.
     *
     * @return McpClient the client of the administrator
     */
    protected static function mcpWithForms(): McpClient
    {
        $signIn = new SignIn(self::mautic(), MauticInstallation::ADMIN_USERNAME, MauticInstallation::ADMIN_PASSWORD);

        return new McpClient(self::mautic()->http, self::mautic()->baseUrl, $signIn->accessToken(self::EMAILS_LIVE), ['elicitation' => new \stdClass()]);
    }

    /**
     * Creates a user with a new role and returns an MCP client of that user.
     *
     * @param array<string, list<string>> $permissions  what the role allows, by Mautic permission
     * @param list<string>                $scopes       the scopes the client has
     * @param array<string, object>       $capabilities what the client can do in its session, such as showing forms ("elicitation")
     *
     * @return McpClient the client
     */
    protected static function mcpWithRole(array $permissions, array $scopes, array $capabilities = []): McpClient
    {
        $username = 'user-'.bin2hex(random_bytes(4));
        $password = 'Functional-Us3r-Passw0rd!';
        self::mautic()->api('POST', 'users/new', [
            'username'      => $username,
            'firstName'     => 'Functional',
            'lastName'      => 'User',
            'email'         => $username.'@example.com',
            'role'          => self::createRole($permissions),
            'plainPassword' => ['password' => $password, 'confirm' => $password],
        ]);

        return new McpClient(self::mautic()->http, self::mautic()->baseUrl, (new SignIn(self::mautic(), $username, $password))->accessToken($scopes), $capabilities);
    }

    /**
     * Creates a role through Mautic's API.
     *
     * @param array<string, list<string>> $permissions what it allows, by Mautic permission
     *
     * @return int its ID
     */
    protected static function createRole(array $permissions): int
    {
        return self::mautic()->api('POST', 'roles/new', ['name' => 'Functional test', 'isAdmin' => 0, 'rawPermissions' => $permissions])['role']['id'];
    }

    /**
     * Creates a contact through Mautic's API.
     *
     * @param array<string, mixed> $fields its fields
     *
     * @return int its ID
     */
    protected static function createContact(array $fields): int
    {
        return self::mautic()->api('POST', 'contacts/new', $fields)['contact']['id'];
    }

    /**
     * Creates a published segment through Mautic's API.
     *
     * @param string $name its name
     *
     * @return int its ID
     */
    protected static function createSegment(string $name): int
    {
        return self::mautic()->api('POST', 'segments/new', ['name' => $name, 'isPublished' => 1])['list']['id'];
    }

    /**
     * Creates a segment with filters through MCP. Mautic has not filled it yet.
     *
     * @param string                     $name    its name
     * @param list<array<string, mixed>> $filters its filters
     *
     * @return int its ID
     */
    protected static function createDynamicSegment(string $name, array $filters): int
    {
        return self::mcp(self::CONTACTS_WRITE)->data('create_segment', ['name' => $name, 'filters' => $filters])['id'];
    }

    /**
     * Makes an email leave out the contacts of a segment.
     *
     * @param int $emailId   the email
     * @param int $segmentId the segment
     */
    protected static function excludeSegment(int $emailId, int $segmentId): void
    {
        self::mautic()->execute('INSERT INTO email_list_excluded (email_id, leadlist_id) VALUES (?, ?)', $emailId, $segmentId);
    }

    /**
     * Adds a contact to a segment through Mautic's API.
     *
     * @param int $segmentId the segment
     * @param int $contactId the contact
     */
    protected static function addToSegment(int $segmentId, int $contactId): void
    {
        self::mautic()->api('POST', sprintf('segments/%d/contact/%d/add', $segmentId, $contactId));
    }

    /**
     * Creates an email draft through MCP.
     *
     * @param array<string, mixed> $settings the settings that differ from a short template email
     *
     * @return int its ID
     */
    protected static function createEmailDraft(array $settings): int
    {
        return self::mcp(self::WRITE)->data('create_email_draft', $settings + ['subject' => 'x', 'html' => '<p>x</p>', 'topic' => ''])['id'];
    }

    /**
     * Creates a segment email draft with an unsubscribe link through MCP.
     *
     * @param string $name      its name
     * @param int    $segmentId its segment
     *
     * @return int its ID
     */
    protected static function createSegmentEmail(string $name, int $segmentId): int
    {
        return self::createEmailDraft([
            'name' => $name, 'type' => 'segment', 'segmentIds' => [$segmentId],
            'html' => '<html><body><p>Hallo</p><a href="{unsubscribe_url}">Abmelden</a></body></html>',
        ]);
    }

    /**
     * Calls publish_email and answers its form.
     *
     * @param array<string, mixed> $arguments the arguments of the call
     * @param array<string, mixed> $answer    the answer to the form
     *
     * @return array<string, mixed> the data the tool returns after the answer
     */
    protected static function publishEmail(array $arguments, array $answer = self::CONFIRMATION): array
    {
        return self::mcp(self::EMAILS_LIVE)->callWithForms('publish_email', $arguments, self::answers($arguments, $answer))->data();
    }

    /**
     * Calls publish_email and returns the answers for a second call.
     *
     * @param array<string, mixed> $arguments the arguments of the call
     * @param array<string, mixed> $answer    the answer to its form
     *
     * @return array<string, array<string, mixed>> the answer by the name of the form
     */
    protected static function answers(array $arguments, array $answer = self::CONFIRMATION): array
    {
        return array_map(static fn (): array => $answer, self::mcp(self::EMAILS_LIVE)->callWithForms('publish_email', $arguments)->forms());
    }

    /**
     * Publishes an item the way a person does, through Mautic's API.
     *
     * @param string $type the type in the API path, such as "emails"
     * @param int    $id   its ID
     */
    protected static function publish(string $type, int $id): void
    {
        self::mautic()->api('PATCH', sprintf('%s/%d/edit', $type, $id), ['isPublished' => 1]);
    }

    /**
     * Returns an email as Mautic's API shows it.
     *
     * @param int $id its ID
     *
     * @return array<string, mixed> its settings
     */
    protected static function email(int $id): array
    {
        return self::mautic()->api('GET', 'emails/'.$id)['email'];
    }

    /**
     * Returns a contact as Mautic's API shows it.
     *
     * @param int $id its ID
     *
     * @return array<string, mixed> its data
     */
    protected static function contact(int $id): array
    {
        return self::mautic()->api('GET', 'contacts/'.$id)['contact'];
    }

    /**
     * Returns the number of contacts Mautic's API finds.
     *
     * @param string $search the search text
     *
     * @return int the number of contacts
     */
    protected static function contactCount(string $search): int
    {
        return (int) self::mautic()->api('GET', 'contacts?'.http_build_query(['search' => $search]))['total'];
    }

    /**
     * Creates a campaign for a segment through MCP and starts it.
     *
     * @param string                     $name      its name
     * @param int                        $segmentId the segment whose contacts enter it
     * @param list<array<string, mixed>> $steps     its steps
     *
     * @return int its ID
     */
    protected static function startCampaign(string $name, int $segmentId, array $steps): int
    {
        $id = self::mcp(self::WRITE)->data('create_campaign_draft', ['name' => $name, 'segmentIds' => [$segmentId]])['id'];
        self::mcp(self::WRITE)->data('set_campaign_steps', ['id' => $id, 'steps' => $steps]);
        self::publish('campaigns', $id);

        return $id;
    }

    /**
     * Runs Mautic's campaign jobs for one campaign.
     *
     * @param int $id the campaign
     *
     * @return string the output of the job that runs the steps
     */
    protected static function runCampaign(int $id): string
    {
        self::mautic()->console('mautic:campaigns:update', '-i', (string) $id);

        return self::mautic()->console('mautic:campaigns:trigger', '-i', (string) $id);
    }

    /**
     * Turns the steps of get_campaign into the input of set_campaign_steps.
     *
     * @param list<array<string, mixed>> $steps the steps with their counters
     *
     * @return list<array<string, mixed>> the steps without them
     */
    protected static function editableSteps(array $steps): array
    {
        return array_map(static function (array $step): array {
            unset($step['kind'], $step['contacts']);
            if ([] === ($step['properties'] ?? null)) {
                $step['properties'] = new \stdClass();
            }

            return $step;
        }, $steps);
    }
}
