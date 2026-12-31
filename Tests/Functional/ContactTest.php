<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\Depends;

/**
 * Contacts and static segments, the way an assistant syncs a CRM.
 */
final class ContactTest extends FunctionalTestCase
{
    private const ADA     = ['email' => 'ada@example.com', 'fields' => ['firstname' => 'Ada', 'lastname' => 'Lovelace', 'company' => 'Analytical GmbH', 'position' => 'CTO'], 'tags' => ['twenty', 'customer']];
    private const BOUNCED = ['email' => 'bounce@example.com', 'fields' => ['firstname' => 'Bounced', 'city' => 'Kiel'], 'tags' => ['twenty']];

    private static int $bouncedId;
    private static int $campaignSegmentId;
    private static int $campaignId;

    /** Creates a contact whose email bounced and a segment with a running campaign. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$bouncedId = self::createContact(['email' => 'bounce@example.com']);
        self::mautic()->api('POST', sprintf('contacts/%d/dnc/email/add', self::$bouncedId), ['reason' => 2, 'comments' => 'bounced']);
        self::$campaignSegmentId = self::createSegment('Segment of a running campaign');
        self::$campaignId        = self::startCampaign('Running campaign', self::$campaignSegmentId, [['key' => 'points', 'type' => 'lead.changepoints', 'properties' => ['points' => 1]]]);
    }

    /** A contact is found by address. */
    public function testSearchContacts(): void
    {
        self::assertSame('bounce@example.com', self::mcp(self::WRITE)->data('search_contacts', ['search' => 'bounce@example.com'])['contacts'][0]['email']);
    }

    /** A contact shows why it gets no email. */
    public function testContactShowsDoNotContact(): void
    {
        self::assertSame('bounced', self::mcp(self::WRITE)->data('get_contact', ['id' => self::$bouncedId])['do_not_contact'][0]['reason']);
    }

    /** The contact fields are listed, with the address as the unique one. */
    public function testListContactFields(): void
    {
        $fields = array_column(self::mcp(self::READ)->data('list_contact_fields')['fields'], null, 'alias');

        self::assertTrue($fields['email']['unique']);
        self::assertArrayHasKey('firstname', $fields);
        self::assertArrayHasKey('company', $fields);
    }

    /** A dry run counts new, existing and invalid contacts, names the running campaign and saves nothing. */
    public function testDryRunSavesNothing(): void
    {
        $dry = self::mcp(self::CONTACTS_WRITE)->data('upsert_contacts', [
            'contacts' => [
                self::ADA,
                self::BOUNCED,
                ['email' => 'grace@example.com', 'fields' => ['firstname' => 'Grace', 'shoe_size' => '42']],
                ['email' => 'not-an-email', 'fields' => ['firstname' => 'Broken']],
            ],
            'segmentIds' => [self::$campaignSegmentId],
            'dryRun'     => true,
        ]);
        $errors = array_column(array_filter($dry['results'], static fn (array $result): bool => 'failed' === $result['status']), 'error');

        self::assertTrue($dry['dry_run']);
        self::assertEquals(['created' => 1, 'updated' => 1, 'unchanged' => 0, 'failed' => 2], $dry['counts']);
        self::assertMatchesRegularExpression('/Unknown contact field.*shoe_size/', $errors[0]);
        self::assertStringContainsString('Invalid email', $errors[1]);
        self::assertContains(self::$campaignId, array_column($dry['live_effects']['running_campaigns'], 'id'));
        self::assertSame(0, self::contactCount('ada@example.com'));
    }

    /**
     * A static segment is created and published.
     *
     * @return array{id: int, alias: string} the segment
     */
    #[Depends('testDryRunSavesNothing')]
    public function testCreateSegment(): array
    {
        $segment = self::mcp(self::CONTACTS_WRITE)->data('create_segment', ['name' => 'Twenty import', 'description' => 'Contacts from Twenty']);

        self::assertTrue(self::mautic()->api('GET', 'segments/'.$segment['id'])['list']['isPublished']);

        return ['id' => $segment['id'], 'alias' => $segment['alias']];
    }

    /**
     * New contacts are created and existing ones updated by address, and Do Not Contact stays.
     *
     * @param array{id: int, alias: string} $segment the segment they join
     *
     * @return int the new contact
     */
    #[Depends('testCreateSegment')]
    public function testUpsertCreatesAndUpdates(array $segment): int
    {
        $counts  = self::mcp(self::CONTACTS_WRITE)->data('upsert_contacts', ['contacts' => [self::ADA, self::BOUNCED], 'segmentIds' => [$segment['id']]])['counts'];
        $adaId   = self::mcp(self::READ)->data('search_contacts', ['search' => 'ada@example.com'])['contacts'][0]['id'];
        $ada     = self::contact($adaId);
        $bounced = self::mcp(self::READ)->data('get_contact', ['id' => self::$bouncedId]);

        self::assertSame([1, 1], [$counts['created'], $counts['updated']]);
        self::assertSame('Analytical GmbH', $ada['fields']['all']['company']);
        self::assertSame('CTO', $ada['fields']['all']['position']);
        self::assertEqualsCanonicalizing(['customer', 'twenty'], array_column($ada['tags'], 'tag'));
        self::assertSame('Kiel', $bounced['fields']['city']);
        self::assertSame('bounced', $bounced['do_not_contact'][0]['reason']);
        self::assertContains($segment['id'], array_column($bounced['segments'], 'id'));

        return $adaId;
    }

    /**
     * The same data again changes nothing, and without overwrite only empty fields are filled.
     *
     * @param array{id: int, alias: string} $segment the segment
     * @param int                           $adaId   the contact
     */
    #[Depends('testCreateSegment')]
    #[Depends('testUpsertCreatesAndUpdates')]
    public function testUpsertKeepsExistingData(array $segment, int $adaId): void
    {
        $again = self::mcp(self::CONTACTS_WRITE)->data('upsert_contacts', ['contacts' => [self::ADA], 'segmentIds' => [$segment['id']]]);
        $kept  = self::mcp(self::CONTACTS_WRITE)->data('upsert_contacts', [
            'contacts'  => [['email' => 'ada@example.com', 'fields' => ['company' => 'Other AG', 'city' => 'Berlin']]],
            'overwrite' => false,
        ]);

        self::assertSame(1, $again['counts']['unchanged']);
        self::assertSame(['city'], $kept['results'][0]['changed_fields']);
        self::assertSame('Analytical GmbH', self::contact($adaId)['fields']['all']['company']);
    }

    /**
     * The members of a segment are exported with all fields, and one is removed.
     *
     * @param array{id: int, alias: string} $segment the segment
     * @param int                           $adaId   the contact to remove
     */
    #[Depends('testCreateSegment')]
    #[Depends('testUpsertCreatesAndUpdates')]
    public function testSegmentMembers(array $segment, int $adaId): void
    {
        $search  = ['search' => 'segment:'.$segment['alias'], 'includeFields' => true];
        $members = self::mcp(self::READ)->data('search_contacts', $search);
        $removed = self::mcp(self::CONTACTS_WRITE)->data('remove_contacts_from_segment', ['segmentId' => $segment['id'], 'contactIds' => [$adaId]]);

        self::assertSame(2, $members['total']);
        self::assertSame('CTO', array_column($members['contacts'], null, 'email')['ada@example.com']['fields']['position']);
        self::assertSame('removed', $removed['results'][0]['status']);
        self::assertSame(1, self::mcp(self::READ)->data('search_contacts', $search)['total']);
    }

    /**
     * A dry run of adding a contact to a segment names the running campaign and adds nobody.
     *
     * @param int $adaId the contact
     */
    #[Depends('testUpsertCreatesAndUpdates')]
    public function testAddingToSegmentDryRun(int $adaId): void
    {
        $dry     = self::mcp(self::CONTACTS_WRITE)->data('add_contacts_to_segment', ['segmentId' => self::$campaignSegmentId, 'contactIds' => [$adaId], 'dryRun' => true]);
        $contact = self::mcp(self::READ)->data('get_contact', ['id' => $adaId]);

        self::assertTrue($dry['dry_run']);
        self::assertSame('added', $dry['results'][0]['status']);
        self::assertContains(self::$campaignId, array_column($dry['live_effects']['running_campaigns'], 'id'));
        self::assertNotContains(self::$campaignSegmentId, array_column($contact['segments'], 'id'));
    }
}
