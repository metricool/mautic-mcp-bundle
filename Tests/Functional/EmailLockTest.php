<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * With the parameter kopexa_mcp_live_email_edits off, the tools change only drafts that were never sent.
 */
final class EmailLockTest extends FunctionalTestCase
{
    private const PUBLISHED_ERROR = 'Nothing was changed: the email is published. Ask the user if you should unpublish it';

    private static int $segmentId;
    private static int $publishedId;

    /** Switches the parameter off, and creates a segment and a published email. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::mautic()->setParameters(['kopexa_mcp_live_email_edits' => false]);
        self::$segmentId   = self::createSegment('Lock segment');
        self::$publishedId = self::createEmailDraft(['name' => 'Published']);
        self::publish('emails', self::$publishedId);
    }

    /** Switches the parameter on again for the other tests. */
    public static function tearDownAfterClass(): void
    {
        self::mautic()->setParameters(['kopexa_mcp_live_email_edits' => true]);
    }

    /**
     * A published email does not change, not even with the scope to publish.
     *
     * @param string               $tool      the tool that changes emails
     * @param array<string, mixed> $arguments the change
     */
    #[DataProvider('changes')]
    public function testPublishedEmailDoesNotChange(string $tool, array $arguments): void
    {
        $error = self::mcp(self::EMAILS_LIVE)->error($tool, ['id' => self::$publishedId] + $arguments);
        $email = self::email(self::$publishedId);

        self::assertStringStartsWith(self::PUBLISHED_ERROR, $error);
        self::assertSame(['Published', 'x', '<p>x</p>', true], [$email['name'], $email['subject'], $email['customHtml'], $email['isPublished']]);
    }

    /**
     * Returns changes to an email.
     *
     * @return array<string, array{string, array<string, mixed>}> the tool and its arguments
     */
    public static function changes(): array
    {
        return [
            'subject'           => ['update_email', ['subject' => 'Changed']],
            'name'              => ['update_email', ['name' => 'Changed']],
            'dry run'           => ['update_email', ['subject' => 'Changed', 'dryRun' => true]],
            'links'             => ['update_email', ['replaceLinks' => [['from' => 'https://example.com', 'to' => 'https://example.org']]]],
            'panels'            => ['update_email_layout', ['panels' => [['type' => 'article']]]],
            'panels in dry run' => ['update_email_layout', ['panels' => [['type' => 'article']], 'dryRun' => true]],
        ];
    }

    /** Once it is unpublished, the email changes. Published again, it has the new text and its old start date. */
    public function testUnpublishedEmailChanges(): void
    {
        $id     = self::createSegmentEmail('Scheduled', self::$segmentId);
        $client = self::mcp(self::EMAILS_LIVE);
        self::publishEmail(['id' => $id, 'publishUp' => '2030-01-01T09:00:00+01:00']);
        self::assertStringStartsWith(self::PUBLISHED_ERROR, $client->error('update_email', ['id' => $id, 'subject' => 'Changed']));

        $client->data('publish_email', ['id' => $id, 'publish' => false]);
        $client->data('update_email', ['id' => $id, 'subject' => 'Changed']);
        self::publishEmail(['id' => $id]);

        self::assertSame(
            [['subject' => 'Changed', 'is_published' => 1, 'publish_up' => '2030-01-01 08:00:00']],
            self::mautic()->rows('SELECT subject, is_published, publish_up FROM emails WHERE id = ?', $id)
        );
    }

    /**
     * An email that somebody already got does not change, also when it is not published any more.
     *
     * @param int $isPublished 1 while it is published, else 0
     */
    #[TestWith([1])]
    #[TestWith([0])]
    public function testSentEmailDoesNotChange(int $isPublished): void
    {
        $id = self::createEmailDraft(['name' => 'Sent']);
        self::mautic()->execute('UPDATE emails SET sent_count = 1, is_published = ? WHERE id = ?', $isPublished, $id);

        $error = self::mcp(self::EMAILS_LIVE)->error('update_email', ['id' => $id, 'subject' => 'Changed']);

        self::assertStringStartsWith('Nothing was changed: the email was already sent. On this Mautic instance, only a person can change it, in Mautic: ', $error);
        self::assertStringEndsWith('/s/emails/view/'.$id, $error);
        self::assertSame('x', self::email($id)['subject']);
    }

    /** An email of a published campaign does not change, also when it is unpublished: the campaign would go on without it. */
    public function testEmailOfPublishedCampaignDoesNotChange(): void
    {
        $id         = self::createEmailDraft(['name' => 'In campaign']);
        $client     = self::mcp(self::EMAILS_LIVE);
        $campaignId = self::mcp(self::WRITE)->data('create_campaign_draft', ['name' => 'Lock campaign', 'segmentIds' => [self::$segmentId]])['id'];
        self::mcp(self::WRITE)->data('set_campaign_steps', ['id' => $campaignId, 'steps' => [
            ['key' => 'mail', 'type' => 'email.send', 'properties' => ['email' => $id, 'email_type' => 'marketing']],
        ]]);
        self::publish('emails', $id);
        $draftCampaignError = $client->error('update_email', ['id' => $id, 'subject' => 'Changed']);
        self::publish('campaigns', $campaignId);

        $error = $client->error('update_email', ['id' => $id, 'subject' => 'Changed']);
        $client->data('publish_email', ['id' => $id, 'publish' => false]);
        $unpublishedError = $client->error('update_email', ['id' => $id, 'subject' => 'Changed']);
        $email            = self::email($id);

        self::assertStringStartsWith(self::PUBLISHED_ERROR, $draftCampaignError);
        self::assertStringStartsWith('Nothing was changed: the email is part of a published campaign. On this Mautic instance, only a person can change it, in Mautic: ', $error);
        self::assertSame($error, $unpublishedError);
        self::assertSame(['x', false], [$email['subject'], $email['isPublished']]);
    }
}
