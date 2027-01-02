<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\TestWith;

/**
 * What a user with the tools for emails and segments, but not for contacts, learns about single contacts: nothing.
 */
final class ContactPrivacyTest extends FunctionalTestCase
{
    private const START        = '2030-01-01T09:00:00+01:00';
    private const HIDDEN_COUNT = 'fewer than 100';

    private static McpClient $client;

    /** Signs in a user whose role has all rights for emails and segments, and no tools for contacts. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$client = self::mcpWithRole(
            ['kopexa_mcp:tools' => ['emails', 'segments'], 'email:emails' => ['full'], 'lead:lists' => ['full']],
            [...self::EMAILS_LIVE, 'mcp:contacts:write']
        );
    }

    /**
     * Every answer with the size of a segment shows a text in its place, until the segment has 100 contacts.
     *
     * @param int        $contactCount the contacts of the segment
     * @param int|string $visibleCount what the user sees
     */
    #[TestWith([99, self::HIDDEN_COUNT])]
    #[TestWith([100, 100])]
    public function testSmallNumbersAreHidden(int $contactCount, int|string $visibleCount): void
    {
        $name      = 'Size '.$contactCount;
        $segmentId = self::createSegment($name);
        self::addContacts($segmentId, $name, $contactCount);
        $draftId     = self::createSegmentEmail('Draft for '.$name, $segmentId);
        $publishedId = self::createSegmentEmail('Published for '.$name, $segmentId);
        self::publishEmail(['id' => $publishedId, 'publishUp' => self::START]);

        $segments      = self::$client->data('list_segments', ['search' => $name])['segments'];
        $adminSegments = self::mcp(self::CONTACTS_WRITE)->data('list_segments', ['search' => $name])['segments'];

        $effects = self::$client->data('publish_email', ['id' => $draftId, 'publishUp' => self::START, 'dryRun' => true])['live_effects'];
        $forms    = self::$client->callWithForms('publish_email', ['id' => $draftId, 'publishUp' => self::START])->forms();
        $pending  = self::$client->data('get_email_stats', ['id' => $publishedId])['pending'];
        $changes  = self::$client->data('update_email', ['id' => $publishedId, 'subject' => 'New', 'dryRun' => true])['live_effects'];

        self::assertSame([$contactCount], array_column($adminSegments, 'contacts'));
        self::assertSame([$visibleCount], array_column($segments, 'contacts'));
        self::assertSame($visibleCount, $effects['recipients']);
        self::assertStringContainsString(sprintf('SENDS this email to %s contact(s)', $visibleCount), $effects['note']);
        self::assertStringContainsString(sprintf('SENDS this email to %s contact(s)', $visibleCount), reset($forms)['message']);
        self::assertSame($visibleCount, $pending);
        self::assertSame($visibleCount, $changes['pending_recipients']);
        self::assertStringContainsString(sprintf('email: %s contact(s) who', $visibleCount), $changes['note']);
    }

    /** The numbers of a segment with filters are hidden before and after it is saved, and while Mautic still has to fill it. */
    public function testSmallNumbersOfFiltersAreHidden(): void
    {
        self::createContact(['email' => 'privacy-filter@example.com', 'city' => 'Husum']);
        $filters = [['field' => 'city', 'operator' => '=', 'value' => 'Husum']];

        $dryRun  = self::$client->data('create_segment', ['name' => 'Husum', 'filters' => $filters, 'dryRun' => true]);
        $created = self::$client->data('create_segment', ['name' => 'Husum', 'filters' => $filters]);
        $change  = self::$client->data('update_segment', ['id' => $created['id'], 'filters' => $filters, 'dryRun' => true]);
        $updated = self::$client->data('update_segment', ['id' => $created['id'], 'filters' => $filters]);
        $emailId = self::createSegmentEmail('To Husum', $created['id']);
        $effects = self::$client->data('publish_email', ['id' => $emailId, 'publishUp' => self::START, 'dryRun' => true])['live_effects'];

        self::assertSame(array_fill(0, 4, self::HIDDEN_COUNT), array_column([$dryRun, $created, $change, $updated], 'matching_contacts'));
        self::assertSame(array_fill(0, 2, self::HIDDEN_COUNT), array_column([$change, $updated], 'current_contacts'));
        self::assertStringEndsWith(', fewer than 100 contact(s) match now.', $created['message']);
        self::assertSame([self::HIDDEN_COUNT], array_column($effects['segments'], 'contacts'));
        self::assertStringContainsString('The numbers are estimates: fewer than 100 contact(s) in "Husum".', $effects['note']);
    }

    /**
     * A filter on a field that identifies a person is rejected.
     *
     * @param string $field  the field
     * @param string $object where it lives
     */
    #[TestWith(['email', 'contact'])]
    #[TestWith(['firstname', 'contact'])]
    #[TestWith(['lastname', 'contact'])]
    #[TestWith(['mobile', 'contact'])]
    #[TestWith(['address1', 'contact'])]
    #[TestWith(['address2', 'contact'])]
    #[TestWith(['company', 'contact'])]
    #[TestWith(['website', 'contact'])]
    #[TestWith(['linkedin', 'contact'])]
    #[TestWith(['companyname', 'company'])]
    #[TestWith(['companyemail', 'company'])]
    #[TestWith(['companyaddress1', 'company'])]
    #[TestWith(['companyaddress2', 'company'])]
    public function testFiltersOnPersonalFieldsAreRejected(string $field, string $object): void
    {
        $error = self::$client->error('create_segment', ['name' => 'One person', 'filters' => [['field' => $field, 'object' => $object, 'operator' => '=', 'value' => 'x']], 'dryRun' => true]);

        self::assertStringStartsWith(sprintf('The field "%s" identifies a person', $field), $error);
    }

    /** A custom field is personal when Mautic uses it to recognize a contact. */
    public function testFilterOnUniqueFieldIsRejected(): void
    {
        $arguments = ['name' => 'One position', 'filters' => [['field' => 'position', 'operator' => '=', 'value' => 'x']], 'dryRun' => true];

        $dryRun = self::$client->data('create_segment', $arguments)['dry_run'];
        self::mautic()->execute("UPDATE lead_fields SET is_unique_identifer = 1 WHERE alias = 'position'");
        $error = self::$client->error('create_segment', $arguments);
        self::mautic()->execute("UPDATE lead_fields SET is_unique_identifer = 0 WHERE alias = 'position'");

        self::assertTrue($dryRun);
        self::assertStringStartsWith('The field "position" identifies a person', $error);
    }

    /** New filters of a saved segment follow the same rule, and a filter for contacts with an address works. */
    public function testFiltersOfSavedSegment(): void
    {
        $segmentId = self::createSegment('Gets filters');

        $error  = self::$client->error('update_segment', ['id' => $segmentId, 'filters' => [['field' => 'email', 'operator' => 'like', 'value' => '%@example.com']]]);
        $dryRun = self::$client->data('update_segment', ['id' => $segmentId, 'filters' => [['field' => 'email', 'operator' => '!empty']], 'dryRun' => true]);

        self::assertStringStartsWith('The field "email" identifies a person', $error);
        self::assertSame('!empty', $dryRun['filters'][0]['operator']);
    }

    /** The list of filters offers only the operators the user may use. */
    public function testListOfFiltersFollowsTheRule(): void
    {
        $fields         = self::$client->data('list_segment_filter_fields')['fields'];
        $companyFields  = array_filter($fields, static fn (array $field): bool => 'companyname' === $field['field']);
        $operators      = array_column($fields, 'operators', 'field');
        $adminOperators = array_column(self::mcp(self::CONTACTS_WRITE)->data('list_segment_filter_fields')['fields'], 'operators', 'field');

        self::assertSame(['company', 'company_all'], array_column($companyFields, 'object'));
        self::assertSame([$operators['email'], $operators['email']], array_column($companyFields, 'operators'));
        self::assertEqualsCanonicalizing(['empty', '!empty'], $operators['email']);
        self::assertContains('=', $adminOperators['email']);
        self::assertSame($adminOperators['city'], $operators['city']);
    }

    /** The address in a filter somebody else made is not shown. */
    public function testValuesOfPersonalFiltersAreHidden(): void
    {
        $segmentId = self::createDynamicSegment('Made by an administrator', [
            ['field' => 'email', 'operator' => '=', 'value' => 'privacy-value@example.com'],
            ['field' => 'city', 'operator' => '=', 'value' => 'Husum'],
        ]);
        $arguments = ['id' => $segmentId, 'name' => 'New name', 'dryRun' => true];

        $filters      = self::$client->data('update_segment', $arguments);
        $adminFilters = self::mcp(self::CONTACTS_WRITE)->data('update_segment', $arguments);

        self::assertSame(['(hidden: identifies a person)', 'Husum'], array_column($filters['filters_before'], 'value'));
        self::assertSame($filters['filters_before'], $filters['filters']);
        self::assertSame(['privacy-value@example.com', 'Husum'], array_column($adminFilters['filters_before'], 'value'));
    }

    /**
     * Creates contacts in a segment.
     *
     * @param int    $segmentId the segment
     * @param string $lastname  the last name all of them get
     * @param int    $count     how many
     */
    private static function addContacts(int $segmentId, string $lastname, int $count): void
    {
        $rows = [];
        for ($i = 1; $i <= $count; ++$i) {
            array_push($rows, sprintf('size-%d-%d@example.com', $count, $i), $lastname);
        }
        self::mautic()->execute('INSERT INTO leads (is_published, points, email, lastname) VALUES '.implode(', ', array_fill(0, $count, '(1, 0, ?, ?)')), ...$rows);
        self::mautic()->execute('INSERT INTO lead_lists_leads (leadlist_id, lead_id, date_added, manually_removed, manually_added) SELECT ?, id, NOW(), 0, 1 FROM leads WHERE lastname = ?', $segmentId, $lastname);
    }
}
