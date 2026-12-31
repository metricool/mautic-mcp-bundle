<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\Depends;

/**
 * Email drafts, topics, and changes to emails that are published or were sent.
 */
final class EmailTest extends FunctionalTestCase
{
    /** Creates two topics. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        foreach (['Webinare & Events', 'Produkt-Updates'] as $topic) {
            self::mautic()->api('POST', 'categories/new', ['title' => $topic, 'bundle' => 'global', 'isPublished' => 1]);
        }
    }

    /**
     * A new email is an unpublished draft.
     *
     * @return int the email
     */
    public function testDraftIsUnpublished(): int
    {
        $draft = self::mcp(self::WRITE)->data('create_email_draft', [
            'name' => 'Draft', 'subject' => 'Hallo', 'html' => '<html><body><p>Hi</p>{unsubscribe_text}</body></html>', 'type' => 'template',
        ]);

        self::assertFalse($draft['published']);
        self::assertFalse(self::email($draft['id'])['isPublished']);

        return $draft['id'];
    }

    /**
     * A draft can be changed, but its content is locked once it is published.
     *
     * @param int $id the email
     */
    #[Depends('testDraftIsUnpublished')]
    public function testContentIsLockedOncePublished(int $id): void
    {
        self::mcp(self::WRITE)->data('update_email', ['id' => $id, 'subject' => 'Hallo Welt']);
        self::assertSame('Hallo Welt', self::email($id)['subject']);

        self::publish('emails', $id);
        $error = self::mcp(self::WRITE)->error('update_email', ['id' => $id, 'subject' => 'changed']);

        self::assertMatchesRegularExpression('/The email is published: changing subject.*mcp:emails:publish/', $error);
        self::assertSame('Hallo Welt', self::email($id)['subject']);
    }

    /** The topics are listed. */
    public function testListEmailTopics(): void
    {
        $topics = array_column(self::mcp(self::WRITE)->data('list_email_topics')['topics'], 'name');

        self::assertContains('Webinare & Events', $topics);
        self::assertContains('Produkt-Updates', $topics);
    }

    /** A topic is set by name and saved as the category of the email. */
    public function testDraftWithTopic(): void
    {
        $draft = self::mcp(self::WRITE)->data('create_email_draft', ['name' => 'Topic', 'subject' => 'x', 'html' => '<p>x</p>', 'topic' => 'webinare & events']);

        self::assertSame('Webinare & Events', $draft['topic']);
        self::assertArrayNotHasKey('topic_warning', $draft);
        self::assertSame('Webinare & Events', self::email($draft['id'])['category']['title']);
    }

    /** A draft without a topic gets a warning, and its topic can be set and cleared. */
    public function testDraftWithoutTopic(): void
    {
        $draft = self::mcp(self::WRITE)->data('create_email_draft', ['name' => 'No topic', 'subject' => 'x', 'html' => '<p>x</p>']);
        self::assertNull($draft['topic']);
        self::assertStringContainsString('No topic', $draft['topic_warning']);

        self::assertSame('Produkt-Updates', self::mcp(self::WRITE)->data('update_email', ['id' => $draft['id'], 'topic' => 'Produkt-Updates'])['topic']);
        self::assertSame('Produkt-Updates', self::mcp(self::WRITE)->data('get_email', ['id' => $draft['id'], 'includeHtml' => false])['topic']);
        self::assertNull(self::mcp(self::WRITE)->data('update_email', ['id' => $draft['id'], 'topic' => ''])['topic']);
    }

    /** An unknown topic is rejected with the list of topics. */
    public function testUnknownTopicIsRejected(): void
    {
        $error = self::mcp(self::WRITE)->error('create_email_draft', ['name' => 'x', 'subject' => 'x', 'html' => '<p>x</p>', 'topic' => 'Gibtsnicht']);

        self::assertMatchesRegularExpression('/^Unknown topic.*Produkt-Updates/s', $error);
    }

    /**
     * A sent email can be renamed and get a topic with the scope for drafts, and stays published.
     *
     * @return int the email
     */
    public function testSentEmailCanBeRenamed(): int
    {
        $id = self::createEmailDraft(['name' => 'Live', 'subject' => 'Alt', 'html' => '<p>alt</p>']);
        self::publish('emails', $id);
        self::mautic()->execute('UPDATE emails SET sent_count = 3 WHERE id = ?', $id);
        $renamed = self::mcp(self::WRITE)->data('update_email', ['id' => $id, 'name' => 'Live (renamed)', 'topic' => 'produkt-updates']);

        self::assertSame(['name', 'topic'], $renamed['changed']);
        self::assertSame('Produkt-Updates', $renamed['topic']);
        self::assertFalse($renamed['live_effects']['live']);
        self::assertSame(3, $renamed['live_effects']['already_sent']);
        self::assertSame('Produkt-Updates', self::email($id)['category']['title']);
        self::assertTrue(self::email($id)['isPublished']);

        return $id;
    }

    /**
     * The content, sender and topic of a sent email are locked with the scope for drafts.
     *
     * @param int $id the email
     *
     * @return int the email
     */
    #[Depends('testSentEmailCanBeRenamed')]
    public function testSentEmailIsLocked(int $id): int
    {
        $client = self::mcp(self::WRITE);

        self::assertMatchesRegularExpression('/^The email is published: changing topic.*mcp:emails:publish/s', $client->error('update_email', ['id' => $id, 'topic' => 'Webinare & Events']));
        self::assertStringStartsWith('The email is published', $client->error('update_email', ['id' => $id, 'topic' => '']));
        self::assertStringStartsWith('The email is published: changing subject, fromName', $client->error('update_email', ['id' => $id, 'subject' => 'Neu', 'fromName' => 'Kopexa']));
        self::assertSame('Produkt-Updates', self::email($id)['category']['title']);
        self::assertSame('Alt', self::email($id)['subject']);

        return $id;
    }

    /**
     * Every setting of a sent email changes with the publish scope, and a dry run lists the changes first.
     *
     * @param int $id the email
     *
     * @return int the email
     */
    #[Depends('testSentEmailIsLocked')]
    public function testSentEmailChangesWithPublishScope(int $id): int
    {
        $changes = [
            'subject'        => 'Neu',
            'html'           => '<p>neu</p>',
            'plainText'      => 'neu',
            'preheader'      => 'Vorschau',
            'language'       => 'en',
            'fromName'       => 'Kopexa',
            'fromAddress'    => 'news@example.com',
            'replyToAddress' => 'reply@example.com',
            'topic'          => 'Webinare & Events',
        ];
        $dry = self::mcp(self::EMAILS_LIVE)->data('update_email', ['id' => $id, 'dryRun' => true] + $changes);

        self::assertTrue($dry['dry_run']);
        self::assertTrue($dry['live_effects']['live']);
        self::assertContains('topic', $dry['live_effects']['live_fields']);
        self::assertContains('fromAddress', $dry['live_effects']['live_fields']);
        self::assertCount(9, $dry['changed']);
        self::assertSame('Alt', self::email($id)['subject']);

        $updated = self::mcp(self::EMAILS_LIVE)->data('update_email', ['id' => $id] + $changes);
        $email   = self::email($id);

        self::assertStringContainsString('It is live', $updated['message']);
        self::assertSame('Webinare & Events', $email['category']['title']);
        self::assertTrue($email['isPublished']);
        self::assertSame(
            ['Neu', '<p>neu</p>', 'neu', 'Vorschau', 'en', 'Kopexa', 'news@example.com', 'reply@example.com'],
            [$email['subject'], $email['customHtml'], $email['plainText'], $email['preheaderText'], $email['language'], $email['fromName'], $email['fromAddress'], $email['replyToAddress']]
        );

        return $id;
    }

    /**
     * Optional settings are cleared, invalid addresses rejected and unchanged values skipped.
     *
     * @param int $id the email
     */
    #[Depends('testSentEmailChangesWithPublishScope')]
    public function testOptionalSettingsAreCleared(int $id): void
    {
        $client = self::mcp(self::EMAILS_LIVE);
        $client->data('update_email', ['id' => $id, 'fromName' => '', 'replyToAddress' => '', 'topic' => '']);
        $email = self::email($id);

        self::assertEmpty($email['fromName']);
        self::assertEmpty($email['replyToAddress']);
        self::assertNull($email['category']);
        self::assertMatchesRegularExpression('/^fromAddress.*not an email address/s', $client->error('update_email', ['id' => $id, 'fromAddress' => 'kein-mail']));
        self::assertSame('Nothing to change.', $client->data('update_email', ['id' => $id, 'subject' => 'Neu'])['message']);
    }

    /** A new draft takes Mautic's setting "Mailer is owner". */
    public function testMailerIsOwnerFollowsMautic(): void
    {
        $sql   = 'SELECT use_owner_as_mailer FROM emails WHERE id = ?';
        $offId = self::createEmailDraft(['name' => 'Owner off']);
        self::mautic()->setParameters(['mailer_is_owner' => true]);
        try {
            $onId = self::createEmailDraft(['name' => 'Owner on']);
        } finally {
            self::mautic()->setParameters(['mailer_is_owner' => false]);
        }

        self::assertSame(0, self::mautic()->value($sql, $offId));
        self::assertSame(1, self::mautic()->value($sql, $onId));
    }

    /** A test email is filled with a real contact only while the contact tools are on. A sample contact always works. */
    public function testRealContactInTestEmailNeedsContactTools(): void
    {
        $emailId   = self::createEmailDraft(['name' => 'Test email', 'html' => '<p>{contactfield=firstname}</p>']);
        $arguments = ['id' => $emailId, 'previewContactId' => self::createContact(['email' => 'preview@example.com', 'firstname' => 'Preview'])];
        $message   = self::mcp(self::WRITE)->data('send_test_email', $arguments)['message'];

        self::mautic()->setParameters(['kopexa_mcp_tool_groups' => ['emails']]);
        try {
            $error         = self::mcp(self::WRITE)->error('send_test_email', $arguments);
            $sampleMessage = self::mcp(self::WRITE)->data('send_test_email', ['id' => $emailId])['message'];
        } finally {
            self::mautic()->setParameters(['kopexa_mcp_tool_groups' => []]);
        }

        self::assertStringStartsWith('Test of "Test email" sent to', $message);
        self::assertSame('The tools for contacts are switched off on this Mautic instance.', $error);
        self::assertStringStartsWith('Test of "Test email" sent to', $sampleMessage);
    }
}
