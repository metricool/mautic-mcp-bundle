<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Publishing, unpublishing and deleting emails, with what reaches the contacts.
 */
final class EmailLifecycleTest extends FunctionalTestCase
{
    private const UNPUBLISHED_SEGMENT_ERROR = 'The segment "Switched off" of the email is not published, so Mautic does not update its contacts. Use another segment, or ask the user to publish it in Mautic.';
    private const ACCESS_ERROR              = 'you do not have access to one of the lists';

    private static int $segmentId;

    /** Creates a segment with two contacts. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$segmentId = self::createSegment('Publish test');
        foreach (['publish1@example.com', 'publish2@example.com'] as $address) {
            self::addMember(self::$segmentId, $address);
        }
    }

    /**
     * Without the scope nothing is published, and a dry run shows who would get the email.
     *
     * @return int the email
     */
    public function testDryRunPublishesNothing(): int
    {
        $id     = self::createSegmentEmail('Publish test', self::$segmentId);
        $status = self::mcp(self::WRITE)->call('publish_email', ['id' => $id])->status;
        $dry    = self::mcp(self::EMAILS_LIVE)->data('publish_email', ['id' => $id, 'dryRun' => true]);

        self::assertSame(403, $status);
        self::assertTrue($dry['dry_run']);
        self::assertSame('segment', $dry['type']);
        self::assertTrue($dry['live_effects']['sends']);
        self::assertSame(2, $dry['live_effects']['recipients']);
        self::assertStringContainsString('SENDS', $dry['live_effects']['note']);
        self::assertFalse(self::email($id)['isPublished']);

        return $id;
    }

    /** A segment email without an unsubscribe link is not published. */
    public function testUnsubscribeLinkIsRequired(): void
    {
        $id = self::createEmailDraft(['name' => 'No unsubscribe', 'type' => 'segment', 'segmentIds' => [self::$segmentId]]);

        self::assertStringStartsWith('The segment email has no unsubscribe link', self::mcp(self::EMAILS_LIVE)->error('publish_email', ['id' => $id]));
        self::assertFalse(self::email($id)['isPublished']);
    }

    /**
     * An email with broken links is not published. The answer names all of them, and they can be corrected.
     *
     * @param string $type the type of the email
     */
    #[TestWith(['segment'])]
    #[TestWith(['template'])]
    public function testBrokenLinksAreRejected(string $type): void
    {
        $id = self::createEmailDraft([
            'name'       => 'Broken links',
            'type'       => $type,
            'segmentIds' => 'segment' === $type ? [self::$segmentId] : [],
            'html'       => '<a href="app.example.com">Open</a> <a href="https://example.com">Home</a> <a href="www.example.com/plans">Plans</a> <a href="app.example.com">App</a> <a href="{unsubscribe_url}">Unsubscribe</a>',
        ]);

        $error = self::mcp(self::EMAILS_LIVE)->error('publish_email', ['id' => $id]);
        self::mcp(self::WRITE)->data('update_email', ['id' => $id, 'replaceLinks' => [
            ['from' => 'app.example.com', 'to' => 'https://app.example.com'],
            ['from' => 'www.example.com/plans', 'to' => 'https://www.example.com/plans'],
        ]]);

        self::assertSame("Mautic does not accept this email. Correct it first, with update_email or in Mautic:\n- The email contains an invalid URL: app.example.com\n- The email contains an invalid URL: www.example.com/plans", $error);
        self::assertSame('Published.', self::publishEmail(['id' => $id])['message']);
    }

    /** An email is not published with a start after its end, and a dry run changes neither of them. */
    public function testStartAfterTheEndIsRejected(): void
    {
        $id = self::createSegmentEmail('Ends in 2030', self::$segmentId);
        self::mautic()->execute("UPDATE emails SET continue_sending = 1, publish_up = '2029-01-01 08:00:00', publish_down = '2030-01-01 08:00:00' WHERE id = ?", $id);
        $client = self::mcp(self::EMAILS_LIVE);

        $error = $client->error('publish_email', ['id' => $id, 'publishUp' => '2031-01-01T09:00:00+01:00']);

        self::assertStringEndsWith("\n- Please set the stop sending date to be after the start sending date.", $error);
        self::assertTrue($client->data('publish_email', ['id' => $id, 'publishUp' => '2029-06-01T09:00:00+01:00', 'dryRun' => true])['dry_run']);
        self::assertSame(['is_published' => 0, 'publish_up' => '2029-01-01 08:00:00'], self::publication($id));
    }

    /** A published email with a broken link stays published, and publishing it again only says so. */
    public function testPublishedEmailIsNotCheckedAgain(): void
    {
        $id = self::createSegmentEmail('Published with a broken link', self::$segmentId);
        self::publishEmail(['id' => $id, 'publishUp' => '2030-01-01T09:00:00+01:00']);
        self::mautic()->execute('UPDATE emails SET custom_html = ? WHERE id = ?', '<a href="app.example.com">Open</a> {unsubscribe_text}', $id);

        self::assertSame('Already published.', self::mcp(self::EMAILS_LIVE)->data('publish_email', ['id' => $id])['message']);
    }

    /** The answer names each address field that is wrong, also when Mautic has the same message for two of them. */
    public function testWrongAddressesAreNamed(): void
    {
        $id = self::createSegmentEmail('Wrong addresses', self::$segmentId);
        self::mautic()->execute("UPDATE emails SET from_address = 'sender', reply_to_address = 'reply', bcc_address = 'copy' WHERE id = ?", $id);

        $error = self::mcp(self::EMAILS_LIVE)->error('publish_email', ['id' => $id]);

        self::assertStringContainsString("\n- fromAddress: Provided value 'sender' is not an email address", $error);
        self::assertStringEndsWith("\n- replyToAddress: A valid email is required.\n- bccAddress: A valid email is required.", $error);
    }

    /** An email is not published to a segment that the user may not see. */
    public function testSegmentWithoutAccessIsRejected(): void
    {
        $segmentId = self::createSegment('Private');
        $id        = self::createSegmentEmail('To a private segment', $segmentId);
        $client    = self::mcpWithPublisherRole();
        self::setVisibleToOthers($segmentId, false);

        $error = $client->error('publish_email', ['id' => $id, 'dryRun' => true]);
        self::setVisibleToOthers($segmentId, true);

        self::assertStringContainsString(self::ACCESS_ERROR, $error);
        self::assertSame('Dry run, nothing changed.', $client->data('publish_email', ['id' => $id, 'dryRun' => true])['message']);
    }

    /** An email is not published when the user loses access to its segment while the form is open. */
    public function testSegmentAccessLostWhileFormIsOpen(): void
    {
        $segmentId = self::createSegment('Private meanwhile');
        $id        = self::createSegmentEmail('To a segment made private meanwhile', $segmentId);

        $error = self::mcpWithPublisherRole()->callWithOpenForm('publish_email', ['id' => $id], static function () use ($segmentId): array {
            self::setVisibleToOthers($segmentId, false);

            return ['result' => self::CONFIRMATION];
        })->error();

        self::assertStringContainsString(self::ACCESS_ERROR, $error);
        self::assertFalse(self::email($id)['isPublished']);
    }

    /**
     * An email is not published when one of its segments is unpublished, because Mautic does not update its contacts.
     *
     * @param bool $isExcluded true when the email leaves the segment out
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testUnpublishedSegmentIsRejected(bool $isExcluded): void
    {
        $unpublishedId = self::createSegment('Switched off');
        $id            = self::createSegmentEmail('To a segment that is off', $isExcluded ? self::$segmentId : $unpublishedId);
        if ($isExcluded) {
            self::excludeSegment($id, $unpublishedId);
        }
        self::mautic()->execute('UPDATE lead_lists SET is_published = 0 WHERE id = ?', $unpublishedId);

        self::assertSame(self::UNPUBLISHED_SEGMENT_ERROR, self::mcp(self::EMAILS_LIVE)->error('publish_email', ['id' => $id]));
    }

    /** An email is not published when its segment is unpublished while the form is open. */
    public function testSegmentUnpublishedWhileFormIsOpen(): void
    {
        $segmentId = self::createSegment('Switched off');
        $id        = self::createSegmentEmail('To a segment switched off meanwhile', $segmentId);

        $error = self::mcpWithForms()->callWithOpenForm('publish_email', ['id' => $id, 'publishUp' => '2030-01-01T09:00:00+01:00'], static function () use ($segmentId): array {
            self::mautic()->execute('UPDATE lead_lists SET is_published = 0 WHERE id = ?', $segmentId);

            return ['result' => self::CONFIRMATION];
        })->error();

        self::assertSame(self::UNPUBLISHED_SEGMENT_ERROR, $error);
        self::assertFalse(self::email($id)['isPublished']);
    }

    /**
     * An email with a date starts at that date.
     *
     * @param int $id the email
     *
     * @return int the published email
     */
    #[Depends('testDryRunPublishesNothing')]
    public function testPublishAtDate(int $id): int
    {
        $published = self::publishEmail(['id' => $id, 'publishUp' => '2030-01-01T09:00:00+01:00']);

        self::assertTrue($published['published']);
        self::assertSame('2030-01-01T09:00:00+01:00', $published['live_effects']['when']);
        self::assertTrue(self::email($id)['isPublished']);
        self::assertStringStartsWith('2030-01-01', self::email($id)['publishUp']);

        return $id;
    }

    /**
     * An email published again keeps its date, and cannot be deleted while it is published.
     *
     * @param int $id the published email
     */
    #[Depends('testPublishAtDate')]
    public function testPublishAgainKeepsTheDate(int $id): void
    {
        $client = self::mcp(self::EMAILS_LIVE);
        self::assertStringStartsWith('The email is published. Unpublish it first', $client->error('delete_email', ['id' => $id]));

        self::assertFalse($client->data('publish_email', ['id' => $id, 'publish' => false])['published']);
        self::assertFalse(self::email($id)['isPublished']);

        $again = self::publishEmail(['id' => $id]);
        self::assertTrue($again['published']);
        self::assertStringStartsWith('2030-01-01', $again['live_effects']['when']);
        self::assertStringStartsWith('2030-01-01', self::email($id)['publishUp']);
    }

    /** An email without a date goes out with the next broadcast run. */
    public function testPublishWithoutDateSends(): void
    {
        $id        = self::createSegmentEmail('No date', self::$segmentId);
        $published = self::publishEmail(['id' => $id]);

        self::assertTrue($published['published']);
        self::assertSame('with the next broadcast run (cron)', $published['live_effects']['when']);
        self::assertSame(2, self::sentCountAfterBroadcast($id));
    }

    /** An email that was published in Mautic without a date is sent once the tool publishes it. */
    public function testPublishSendsUnscheduledEmail(): void
    {
        $id = self::mautic()->api('POST', 'emails/new', [
            'name' => 'Not scheduled', 'subject' => 'x', 'customHtml' => '<a href="{unsubscribe_url}">x</a>', 'emailType' => 'list', 'lists' => [self::$segmentId], 'isPublished' => 1,
        ])['email']['id'];
        self::mcp(self::EMAILS_LIVE)->data('publish_email', ['id' => $id, 'publish' => false]);
        self::assertSame(['is_published' => 0, 'publish_up' => null], self::publication($id));

        self::publish('emails', $id);
        self::assertSame(['is_published' => 1, 'publish_up' => null], self::publication($id));

        self::assertSame('Published.', self::publishEmail(['id' => $id])['message']);
        self::assertSame(2, self::sentCountAfterBroadcast($id));
    }

    /**
     * People who join the segment after the start get the email only with "Continue sending" on, and the answers say so.
     *
     * @param bool   $continueSending   the setting of the email
     * @param string $expectedNote      what publish_email says about them
     * @param int    $expectedSentCount how often the email is sent once one more contact has joined
     */
    #[TestWith([false, 'People who join its segments after the start do not get it.', 1])]
    #[TestWith([true, 'and later to new segment members.', 2])]
    public function testLaterSegmentMembers(bool $continueSending, string $expectedNote, int $expectedSentCount): void
    {
        $segmentId     = self::createSegmentWithOldMember('Later members');
        $lateContactId = self::createContact(['email' => 'late@example.com']);
        $id            = self::createSegmentEmail('Later members', $segmentId);
        self::mautic()->execute('UPDATE emails SET continue_sending = ? WHERE id = ?', (int) $continueSending, $id);

        $note = self::publishEmail(['id' => $id])['live_effects']['note'];
        self::assertSame(1, self::sentCountAfterBroadcast($id));
        $listedEmailIds = self::emailIdsForNewMember($segmentId, $lateContactId);
        self::addToSegment($segmentId, $lateContactId);

        self::assertStringEndsWith($expectedNote, $note);
        self::assertSame($continueSending ? [$id] : [], $listedEmailIds);
        self::assertSame($expectedSentCount, self::sentCountAfterBroadcast($id));
    }

    /** People who join the segment before the start date get the email, so the answer names it. */
    public function testMembersBeforeTheStartAreShownTheEmail(): void
    {
        $segmentId = self::createSegment('Scheduled');
        $id        = self::createSegmentEmail('Scheduled', $segmentId);
        self::publishEmail(['id' => $id, 'publishUp' => '2030-01-01T09:00:00+01:00']);

        self::assertSame([$id], self::emailIdsForNewMember($segmentId, self::createContact(['email' => 'before@example.com'])));
    }

    /** An email published in Mautic without a date is not sent, so the answer does not name it. */
    public function testEmailWithoutDateIsNotShown(): void
    {
        $segmentId = self::createSegment('No start date');
        $contactId = self::createContact(['email' => 'undated@example.com']);
        $id        = self::createSegmentEmail('No start date', $segmentId);
        self::mautic()->execute('UPDATE emails SET is_published = 1, continue_sending = 1 WHERE id = ?', $id);

        self::assertSame([], self::emailIdsForNewMember($segmentId, $contactId));
        self::addToSegment($segmentId, $contactId);
        self::assertSame(0, self::sentCountAfterBroadcast($id));
    }

    /**
     * The dry run counts the people the email reaches with its new start date, not with the one it had. The new date is then
     * moved to the past, as if it had come.
     */
    public function testRecipientsFollowTheNewDate(): void
    {
        $segmentId = self::createSegmentWithOldMember('Second start');
        self::addMember($segmentId, 'joined-between-starts@example.com', '2026-07-01 00:00:00');
        $id = self::createSegmentEmail('Second start', $segmentId);
        self::mautic()->execute('UPDATE emails SET publish_up = ? WHERE id = ?', '2026-06-01 07:00:00', $id);

        self::assertSame(1, self::recipientCount($id));
        self::publishEmail(['id' => $id]);
        self::assertSame(1, self::sentCountAfterBroadcast($id));
        self::assertSame(0, self::recipientCount($id));

        $newStart = '2030-01-01T09:00:00+01:00';
        self::assertSame(1, self::recipientCount($id, $newStart));
        self::publishEmail(['id' => $id, 'publishUp' => $newStart]);
        self::assertSame(['is_published' => 1, 'publish_up' => '2030-01-01 08:00:00'], self::publication($id));
        self::mautic()->execute('UPDATE emails SET publish_up = ? WHERE id = ?', '2026-08-01 07:00:00', $id);
        self::assertSame(2, self::sentCountAfterBroadcast($id));
    }

    /** With "Continue sending" on, the dry run also counts the people who joined after the start. */
    public function testRecipientsWithContinueSending(): void
    {
        $segmentId = self::createSegmentWithOldMember('Continue sending');
        self::addToSegment($segmentId, self::createContact(['email' => 'joined-later@example.com']));
        $id = self::createSegmentEmail('Continue sending', $segmentId);
        self::mautic()->execute('UPDATE emails SET continue_sending = 1, publish_up = ? WHERE id = ?', '2026-06-01 07:00:00', $id);

        self::assertSame(2, self::recipientCount($id));
        self::publishEmail(['id' => $id]);
        self::assertSame(2, self::sentCountAfterBroadcast($id));
    }

    /** A template email gets no start date. */
    public function testTemplateEmailGetsNoDate(): void
    {
        $id = self::createEmailDraft(['name' => 'Template']);
        self::publishEmail(['id' => $id]);

        self::assertSame(['is_published' => 1, 'publish_up' => null], self::publication($id));
    }

    /** An email in a campaign is not deleted, and the campaign is named. */
    public function testEmailInCampaignIsNotDeleted(): void
    {
        $id         = self::createEmailDraft(['name' => 'In campaign']);
        $campaignId = self::mcp(self::WRITE)->data('create_campaign_draft', ['name' => 'Delete guard', 'segmentIds' => [self::$segmentId]])['id'];
        self::mcp(self::WRITE)->data('set_campaign_steps', ['id' => $campaignId, 'steps' => [
            ['key' => 'mail', 'type' => 'email.send', 'properties' => ['email' => $id, 'email_type' => 'marketing']],
        ]]);

        self::assertMatchesRegularExpression('/^Campaigns use this email.*Delete guard/s', self::mcp(self::EMAILS_LIVE)->error('delete_email', ['id' => $id]));
        self::assertTrue(self::emailExists($id));
    }

    /** A dry run shows what is lost, then the unpublished email is deleted. */
    public function testDelete(): void
    {
        $id  = self::createSegmentEmail('To delete', self::$segmentId);
        $dry = self::mcp(self::EMAILS_LIVE)->data('delete_email', ['id' => $id, 'dryRun' => true]);

        self::assertTrue($dry['dry_run']);
        self::assertSame(0, $dry['lost']['sent']);
        self::assertTrue(self::emailExists($id));
        self::assertSame('Deleted.', self::mcp(self::EMAILS_LIVE)->data('delete_email', ['id' => $id])['message']);
        self::assertFalse(self::emailExists($id));
    }

    /**
     * Creates a segment with one contact who joined it on 1 January 2026.
     *
     * @param string $name its name
     *
     * @return int its ID
     */
    private static function createSegmentWithOldMember(string $name): int
    {
        $id = self::createSegment($name);
        self::addMember($id, 'member@example.com');

        return $id;
    }

    /**
     * Adds a contact to a segment with a fixed join date.
     *
     * @param int    $segmentId the segment
     * @param string $address   the email address of the contact
     * @param string $joinedAt  when the contact joined, in UTC
     */
    private static function addMember(int $segmentId, string $address, string $joinedAt = '2026-01-01 00:00:00'): void
    {
        $contactId = self::createContact(['email' => $address]);
        self::addToSegment($segmentId, $contactId);
        self::mautic()->execute('UPDATE lead_lists_leads SET date_added = ? WHERE leadlist_id = ? AND lead_id = ?', $joinedAt, $segmentId, $contactId);
    }

    /**
     * Returns how many people would get an email, as a dry run of publishing it shows.
     *
     * @param int         $id        the email
     * @param string|null $publishUp the new start date, or null to keep the one it has
     *
     * @return int the number of people
     */
    private static function recipientCount(int $id, ?string $publishUp = null): int
    {
        return self::mcp(self::EMAILS_LIVE)->data('publish_email', ['id' => $id, 'publishUp' => $publishUp, 'dryRun' => true])['live_effects']['recipients'];
    }

    /**
     * Returns the segment emails a contact would get by joining a segment, as a dry run shows them.
     *
     * @param int $segmentId the segment
     * @param int $contactId the contact
     *
     * @return list<int> the IDs of the emails
     */
    private static function emailIdsForNewMember(int $segmentId, int $contactId): array
    {
        $effects = self::mcp(self::CONTACTS_WRITE)->data('add_contacts_to_segment', ['segmentId' => $segmentId, 'contactIds' => [$contactId], 'dryRun' => true])['live_effects'];

        return array_column($effects['published_segment_emails'], 'id');
    }

    /**
     * Runs Mautic's broadcast job for one email.
     *
     * @param int $id the email
     *
     * @return int how often the email was sent
     */
    private static function sentCountAfterBroadcast(int $id): int
    {
        self::mautic()->console('mautic:broadcasts:send', '--channel=email', '--id='.$id);

        return self::mautic()->value('SELECT sent_count FROM emails WHERE id = ?', $id);
    }

    /**
     * Returns whether an email is published and since when.
     *
     * @param int $id the email
     *
     * @return array{is_published: int, publish_up: string|null} the two columns
     */
    private static function publication(int $id): array
    {
        return self::mautic()->rows('SELECT is_published, publish_up FROM emails WHERE id = ?', $id)[0];
    }

    /**
     * Returns an MCP client that shows forms, of a user who may publish every email but sees only the segments of others
     * that are visible to everybody.
     *
     * @return McpClient the client
     */
    private static function mcpWithPublisherRole(): McpClient
    {
        return self::mcpWithRole([
            'kopexa_mcp:tools' => ['emails'],
            'email:emails'     => ['viewown', 'viewother', 'publishown', 'publishother'],
            'lead:lists'       => ['viewown'],
        ], self::EMAILS_LIVE, ['elicitation' => new \stdClass()]);
    }

    /**
     * Shows a segment to all users, or only to the one who created it.
     *
     * @param int  $segmentId the segment
     * @param bool $isVisible true to show it to all users
     */
    private static function setVisibleToOthers(int $segmentId, bool $isVisible): void
    {
        self::mautic()->execute('UPDATE lead_lists SET is_global = ? WHERE id = ?', (int) $isVisible, $segmentId);
    }

    /**
     * Tells whether an email is in the database.
     *
     * @param int $id the email
     *
     * @return bool true when it exists
     */
    private static function emailExists(int $id): bool
    {
        return 1 === self::mautic()->value('SELECT COUNT(*) FROM emails WHERE id = ?', $id);
    }
}
