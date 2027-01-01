<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\Depends;

/**
 * Custom fields, companies, dynamic segments and the activity of a contact.
 */
final class CrmTest extends FunctionalTestCase
{
    private const QUALIFIED = ['field' => 'deal_stage', 'operator' => '=', 'value' => 'Qualified'];

    private static int $contactId;

    /** Creates the contact of the tests. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$contactId = self::createContact(['email' => 'crm@example.com', 'tags' => 'crm-sync']);
    }

    /** Custom fields are created once, for contacts and companies. */
    public function testCreateContactField(): void
    {
        $client = self::mcp(self::CONTACTS_WRITE);

        self::assertTrue($client->data('create_contact_field', ['label' => 'Twenty ID', 'alias' => 'twenty_id'])['created']);
        self::assertFalse($client->data('create_contact_field', ['label' => 'Twenty ID', 'alias' => 'twenty_id'])['created']);
        self::assertSame('deal_stage', $client->data('create_contact_field', ['label' => 'Deal stage', 'type' => 'select', 'options' => ['Lead', 'Qualified', 'Won']])['alias']);
        self::assertSame('company', $client->data('create_contact_field', ['label' => 'ARR', 'alias' => 'arr', 'type' => 'number', 'object' => 'company'])['object']);
    }

    /** Custom fields and points are written to a contact. */
    #[Depends('testCreateContactField')]
    public function testUpsertWritesCustomFieldsAndPoints(): void
    {
        $counts = self::mcp(self::CONTACTS_WRITE)->data('upsert_contacts', ['contacts' => [
            ['email' => 'crm@example.com', 'fields' => ['twenty_id' => 'tw-1', 'deal_stage' => 'Qualified'], 'points' => 42],
        ]])['counts'];
        $contact = self::contact(self::$contactId);

        self::assertSame(1, $counts['updated']);
        self::assertSame('tw-1', $contact['fields']['all']['twenty_id']);
        self::assertSame('Qualified', $contact['fields']['all']['deal_stage']);
        self::assertSame(42, $contact['points']);
    }

    /** Companies are created with a custom field and a contact, and matched by name. */
    #[Depends('testCreateContactField')]
    public function testUpsertCompanies(): void
    {
        $saved = self::mcp(self::CONTACTS_WRITE)->data('upsert_companies', ['companies' => [
            ['fields' => ['companyname' => 'Kopexa Smoke AG', 'companycity' => 'Kiel', 'arr' => 120000], 'contactIds' => [self::$contactId]],
            ['fields' => ['companycity' => 'no name']],
        ]]);
        $company = self::mcp(self::READ)->data('get_company', ['id' => $saved['results'][0]['id']]);
        $again   = self::mcp(self::CONTACTS_WRITE)->data('upsert_companies', ['companies' => [['fields' => ['companyname' => 'Kopexa Smoke AG', 'companycity' => 'Kiel']]]]);

        self::assertSame([1, 1], [$saved['counts']['created'], $saved['counts']['failed']]);
        self::assertEquals(120000, $company['fields']['arr']);
        self::assertContains(self::$contactId, array_column($company['contacts'], 'id'));
        self::assertSame(1, $again['counts']['unchanged']);
        self::assertSame(1, self::mcp(self::READ)->data('search_companies', ['search' => 'Kopexa Smoke'])['total']);
    }

    /** The segment filters cover fields, behaviour, tags and the choices of a custom field. */
    #[Depends('testCreateContactField')]
    public function testListSegmentFilterFields(): void
    {
        $fields    = self::mcp(self::CONTACTS_WRITE)->data('list_segment_filter_fields')['fields'];
        $behaviors = array_filter($fields, static fn (array $field): bool => 'behaviors' === $field['object']);

        self::assertGreaterThan(5, count($behaviors));
        self::assertSame(1, array_count_values(array_column($fields, 'field'))['tags']);
        self::assertSame(['Lead', 'Qualified', 'Won'], array_column($fields, null, 'field')['deal_stage']['choices']);
    }

    /** A dry run counts the matching contacts and saves no segment. */
    #[Depends('testUpsertWritesCustomFieldsAndPoints')]
    public function testDynamicSegmentDryRun(): void
    {
        $dry = self::mcp(self::CONTACTS_WRITE)->data('create_segment', [
            'name'    => 'Qualified (dry run)',
            'filters' => [self::QUALIFIED, ['field' => 'tags', 'operator' => 'in', 'value' => ['crm-sync']]],
            'dryRun'  => true,
        ]);

        self::assertTrue($dry['dry_run']);
        self::assertSame(1, $dry['matching_contacts']);
        self::assertSame(0, self::mcp(self::READ)->data('list_segments', ['search' => 'Qualified (dry run)'])['total']);
    }

    /**
     * Mautic's segment job fills a dynamic segment.
     *
     * @return int the segment
     */
    #[Depends('testUpsertWritesCustomFieldsAndPoints')]
    public function testDynamicSegmentIsFilled(): int
    {
        $segment = self::mcp(self::CONTACTS_WRITE)->data('create_segment', ['name' => 'Qualified (dynamic)', 'filters' => [self::QUALIFIED]]);
        self::mautic()->console('mautic:segments:update', '-i', (string) $segment['id']);

        self::assertTrue($segment['dynamic']);
        self::assertSame(1, self::contactCount('segment:'.$segment['alias']));

        return $segment['id'];
    }

    /** An operator the field does not have is rejected. */
    public function testInvalidOperatorIsRejected(): void
    {
        $error = self::mcp(self::CONTACTS_WRITE)->error('create_segment', ['name' => 'x', 'filters' => [['field' => 'city', 'operator' => 'between', 'value' => 'x']]]);

        self::assertStringContainsString('not allowed; use one of', $error);
    }

    /**
     * A dry run of new filters shows the count and the live effects.
     *
     * @param int $segmentId the segment
     */
    #[Depends('testDynamicSegmentIsFilled')]
    public function testUpdateSegmentDryRun(int $segmentId): void
    {
        $dry = self::mcp(self::CONTACTS_WRITE)->data('update_segment', [
            'id'      => $segmentId,
            'filters' => [['field' => 'deal_stage', 'operator' => 'in', 'value' => ['Qualified', 'Won']]],
            'dryRun'  => true,
        ]);

        self::assertTrue($dry['dry_run']);
        self::assertSame(1, $dry['matching_contacts']);
        self::assertArrayHasKey('running_campaigns', $dry['live_effects']);
    }

    /** By default, a segment that a published email uses changes, and the answer names the email. */
    public function testUpdateSegmentOfPublishedEmail(): void
    {
        $segmentId = self::createSegment('In use');
        $emailId   = self::createSegmentEmail('Uses the segment', $segmentId);
        self::publishEmail(['id' => $emailId, 'publishUp' => '2030-01-01T09:00:00+01:00']);

        $updated = self::mcp(self::CONTACTS_WRITE)->data('update_segment', ['id' => $segmentId, 'name' => 'Changed']);

        self::assertSame('Changed', $updated['name']);
        self::assertSame([$emailId], array_column($updated['live_effects']['published_segment_emails'], 'id'));
    }

    /** The activity of a contact is listed with its types. */
    #[Depends('testUpsertWritesCustomFieldsAndPoints')]
    public function testContactActivity(): void
    {
        $activity = self::mcp(self::READ)->data('get_contact_activity', ['id' => self::$contactId]);

        self::assertGreaterThan(0, $activity['total']);
        self::assertNotEmpty(array_column($activity['events'], 'type'));
        self::assertGreaterThan(5, count($activity['types']));
    }
}
