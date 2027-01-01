<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The form that asks the user before an email is published, and what is rejected before it is shown.
 */
final class PublishFormTest extends FunctionalTestCase
{
    private const START          = '2030-01-01T09:00:00+01:00';
    private const CHANGED_ERROR = 'Nothing was published: the email, its start or its campaigns changed after the form was shown.';

    /** How long a test has to open its forms before the start passes. */
    private const SECONDS_TO_OPEN_FORMS = 10;

    private static int $segmentId;

    /** Creates a segment with one contact. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$segmentId = self::createSegment('Form segment');
        self::addToSegment(self::$segmentId, self::createContact(['email' => 'form@example.com']));
    }

    /** The form shows what is published, to how many people and when, and nothing is published before the answer. */
    public function testFormShowsWhatIsPublished(): void
    {
        $id   = self::createSegmentEmail('Form email', self::$segmentId);
        $form = self::form(['id' => $id, 'publishUp' => self::START]);

        self::assertSame(
            'Publish this email? Start: Tuesday 1 January 2030, 08:00 (UTC). Publishing SENDS this email to 1 contact(s), except Do-Not-Contact and contacts who switched its topic off. People who join its segments after the start do not get it. Name: "Form email". Subject: "x". Segments: "Form segment".',
            $form['message']
        );
        self::assertEquals(
            ['confirm' => ['type' => 'boolean', 'title' => 'Publish this email', 'description' => 'Nothing happens without this tick.']],
            $form['requestedSchema']['properties']
        );
        self::assertFalse(self::email($id)['isPublished']);
    }

    /** Without a date, the form says that the email goes out now. */
    public function testFormWithoutDate(): void
    {
        $form = self::form(['id' => self::createSegmentEmail('No date', self::$segmentId)]);

        self::assertStringStartsWith('Publish this email? Start: now, with the next broadcast run. ', $form['message']);
    }

    /** The form of a template email names the published campaigns that send it. */
    public function testFormOfTemplateEmail(): void
    {
        $id      = self::createEmailDraft(['name' => 'Form template']);
        $draftId = self::mcp(self::WRITE)->data('create_campaign_draft', ['name' => 'Draft campaign', 'segmentIds' => [self::$segmentId]])['id'];
        self::mcp(self::WRITE)->data('set_campaign_steps', ['id' => $draftId, 'steps' => self::sendSteps($id)]);
        self::startCampaign('Form campaign', self::$segmentId, self::sendSteps($id));

        self::assertSame(
            'Publish this email? Start: now. Published campaigns that use it send it to contacts reaching that step. Name: "Form template". Subject: "x". Published campaigns: "Form campaign".',
            self::form(['id' => $id])['message']
        );
    }

    /** The email is published when the user ticks the box and sends the form. */
    public function testTickedBoxPublishes(): void
    {
        $id        = self::createSegmentEmail('Ticked', self::$segmentId);
        $published = self::publishEmail(['id' => $id, 'publishUp' => self::START]);

        self::assertSame('Published.', $published['message']);
        self::assertTrue(self::email($id)['isPublished']);
    }

    /**
     * Every other answer publishes nothing.
     *
     * @param array<string, mixed> $answer the answer to the form
     */
    #[DataProvider('answersThatDoNotConfirm')]
    public function testOtherAnswersPublishNothing(array $answer): void
    {
        $id     = self::createSegmentEmail('Not confirmed', self::$segmentId);
        $result = self::publishEmail(['id' => $id, 'publishUp' => self::START], $answer);

        self::assertStringStartsWith('Nothing was published: the user did not tick the box and send the form.', $result['message']);
        self::assertFalse($result['published']);
        self::assertStringEndsWith('/s/emails/view/'.$id, $result['url']);
        self::assertFalse(self::email($id)['isPublished']);
    }

    /**
     * Returns the answers that do not confirm.
     *
     * @return array<string, array{array<string, mixed>}> the answers
     */
    public static function answersThatDoNotConfirm(): array
    {
        return [
            'box not ticked'  => [['action' => 'accept', 'content' => ['confirm' => false]]],
            'box left out'    => [['action' => 'accept', 'content' => ['other' => true]]],
            'text in the box' => [['action' => 'accept', 'content' => ['confirm' => 'true']]],
            'declined'        => [['action' => 'decline', 'content' => ['confirm' => true]]],
            'not answered'    => [['action' => 'cancel']],
        ];
    }

    /** A client that cannot show a form publishes nothing, and gets the address of the email in Mautic. */
    public function testClientWithoutFormsPublishesNothing(): void
    {
        $id     = self::createSegmentEmail('No forms', self::$segmentId);
        $result = self::mcp(self::EMAILS_LIVE)->data('publish_email', ['id' => $id]);

        self::assertStringStartsWith('Nothing was published: this app cannot show the form', $result['message']);
        self::assertStringEndsWith('/s/emails/view/'.$id, $result['url']);
        self::assertFalse(self::email($id)['isPublished']);
    }

    /** An answer does not count for an email that changed after the form was shown. The next form shows the change. */
    public function testChangedEmailNeedsNewAnswer(): void
    {
        $id        = self::createSegmentEmail('Changed', self::$segmentId);
        $arguments = ['id' => $id, 'publishUp' => self::START];
        $answers   = self::answers($arguments);
        self::mcp(self::WRITE)->data('update_email', ['id' => $id, 'subject' => 'Changed subject']);

        $error = self::mcp(self::EMAILS_LIVE)->callWithForms('publish_email', $arguments, $answers)->error();

        self::assertStringStartsWith(self::CHANGED_ERROR, $error);
        self::assertFalse(self::email($id)['isPublished']);
        self::assertStringContainsString('Subject: "Changed subject".', self::form($arguments)['message']);
    }

    /** An answer does not count when another campaign sends the email since the form was shown. The next form names it. */
    public function testCampaignStartedWhileFormIsOpen(): void
    {
        $arguments = ['id' => self::createEmailDraft(['name' => 'Used later'])];
        $answers   = self::answers($arguments);
        $error     = self::mcpWithForms()->callWithOpenForm('publish_email', $arguments, static function () use ($arguments): array {
            self::startCampaign('Later campaign', self::$segmentId, self::sendSteps($arguments['id']));

            return ['result' => self::CONFIRMATION];
        })->error();

        self::assertStringStartsWith(self::CHANGED_ERROR, $error);
        self::assertStringStartsWith(self::CHANGED_ERROR, self::mcp(self::EMAILS_LIVE)->callWithForms('publish_email', $arguments, $answers)->error());
        self::assertFalse(self::email($arguments['id'])['isPublished']);
        self::assertStringContainsString('Published campaigns: "Later campaign".', self::form($arguments)['message']);
    }

    /** An answer does not count when a campaign the form named has another name since then. */
    public function testCampaignRenamedWhileFormIsOpen(): void
    {
        $arguments  = ['id' => self::createEmailDraft(['name' => 'Renamed campaign'])];
        $campaignId = self::startCampaign('First name', self::$segmentId, self::sendSteps($arguments['id']));
        $answers    = self::answers($arguments);
        $error      = self::mcpWithForms()->callWithOpenForm('publish_email', $arguments, static function () use ($campaignId): array {
            self::mautic()->api('PATCH', sprintf('campaigns/%d/edit', $campaignId), ['name' => 'Second name']);

            return ['result' => self::CONFIRMATION];
        })->error();

        self::assertStringStartsWith(self::CHANGED_ERROR, $error);
        self::assertStringStartsWith(self::CHANGED_ERROR, self::mcp(self::EMAILS_LIVE)->callWithForms('publish_email', $arguments, $answers)->error());
        self::assertFalse(self::email($arguments['id'])['isPublished']);
        self::assertStringContainsString('Published campaigns: "Second name".', self::form($arguments)['message']);
    }

    /** An answer does not count when the start passes before it: the email would go out at once. */
    public function testStartPassesWhileFormIsOpen(): void
    {
        $id      = self::createSegmentEmail('Date asked for', self::$segmentId);
        $datedId = self::createSegmentEmail('Date of the email', self::$segmentId);
        $client  = self::mcp(self::EMAILS_LIVE);
        $session = self::mcpWithForms();

        $startTime = time() + self::SECONDS_TO_OPEN_FORMS;
        $arguments = ['id' => $id, 'publishUp' => date(DATE_ATOM, $startTime)];
        self::mautic()->execute('UPDATE emails SET publish_up = ? WHERE id = ?', gmdate('Y-m-d H:i:s', $startTime), $datedId);
        $answers      = self::answers($arguments);
        $datedAnswers = self::answers(['id' => $datedId]);
        $sessionError = $session->callWithOpenForm('publish_email', $arguments, self::confirmationAfter($startTime))->error();

        self::assertStringContainsString('is in the past.', $sessionError);
        self::assertStringContainsString('is in the past.', $client->callWithForms('publish_email', $arguments, $answers)->error());
        self::assertStringStartsWith(self::CHANGED_ERROR, $client->callWithForms('publish_email', ['id' => $datedId], $datedAnswers)->error());
        self::assertFalse(self::email($id)['isPublished']);
        self::assertFalse(self::email($datedId)['isPublished']);
    }

    /** An answer still counts when somebody joins the segment after the form was shown. */
    public function testNewContactKeepsAnswer(): void
    {
        $segmentId = self::createSegment('Growing segment');
        $arguments = ['id' => self::createSegmentEmail('Growing', $segmentId), 'publishUp' => self::START];
        $answers   = self::answers($arguments);
        self::addToSegment($segmentId, self::createContact(['email' => 'growing@example.com']));

        $published = self::mcp(self::EMAILS_LIVE)->callWithForms('publish_email', $arguments, $answers)->data();

        self::assertSame('Published.', $published['message']);
        self::assertSame(1, $published['live_effects']['recipients']);
    }

    /** An answer counts only for the email and the date the form showed. */
    public function testAnswerCountsForOneEmailAndDate(): void
    {
        $id      = self::createSegmentEmail('Bound', self::$segmentId);
        $otherId = self::createSegmentEmail('Not bound', self::$segmentId);
        $answers = self::answers(['id' => $id, 'publishUp' => self::START]);

        foreach ([['id' => $id, 'publishUp' => '2029-01-01T09:00:00+01:00'], ['id' => $id], ['id' => $otherId, 'publishUp' => self::START]] as $arguments) {
            self::assertStringStartsWith(
                self::CHANGED_ERROR,
                self::mcp(self::EMAILS_LIVE)->callWithForms('publish_email', $arguments, $answers)->error()
            );
        }
        self::assertFalse(self::email($id)['isPublished']);
        self::assertFalse(self::email($otherId)['isPublished']);
    }

    /** A client with a session gets the form while the call is open. */
    public function testFormInSession(): void
    {
        $id   = self::createSegmentEmail('Session', self::$segmentId);
        $form = [];
        $data = self::mcpWithForms()->callWithOpenForm('publish_email', ['id' => $id, 'publishUp' => self::START], static function (array $shown) use (&$form): array {
            $form = $shown;

            return ['result' => self::CONFIRMATION];
        })->data();

        self::assertStringContainsString('Name: "Session".', $form['message']);
        self::assertSame('Published.', $data['message']);
        self::assertTrue(self::email($id)['isPublished']);
    }

    /** Also in a session, an email that changes while the form is open is not published. */
    public function testEmailChangedWhileFormIsOpen(): void
    {
        $id    = self::createSegmentEmail('Session change', self::$segmentId);
        $error = self::mcpWithForms()->callWithOpenForm('publish_email', ['id' => $id, 'publishUp' => self::START], static function () use ($id): array {
            self::mcp(self::WRITE)->data('update_email', ['id' => $id, 'subject' => 'Changed subject']);

            return ['result' => self::CONFIRMATION];
        })->error();

        self::assertStringStartsWith(self::CHANGED_ERROR, $error);
        self::assertFalse(self::email($id)['isPublished']);
    }

    /** A client that answers the form with an error publishes nothing. */
    public function testFormThatFailsPublishesNothing(): void
    {
        $id   = self::createSegmentEmail('Failed form', self::$segmentId);
        $data = self::mcpWithForms()->callWithOpenForm('publish_email', ['id' => $id], static fn (): array => ['error' => ['code' => -32603, 'message' => 'No form']])->data();

        self::assertStringStartsWith('Nothing was published: the user did not tick the box and send the form.', $data['message']);
        self::assertFalse(self::email($id)['isPublished']);
    }

    /** Taking an email back needs no form, and a dry run shows none. */
    public function testUnpublishAndDryRunShowNoForm(): void
    {
        $id = self::createSegmentEmail('Take back', self::$segmentId);
        self::publishEmail(['id' => $id, 'publishUp' => self::START]);

        self::assertFalse(self::mcp(self::EMAILS_LIVE)->data('publish_email', ['id' => $id, 'publish' => false])['published']);
        self::assertFalse(self::email($id)['isPublished']);
        self::assertTrue(self::mcp(self::EMAILS_LIVE)->data('publish_email', ['id' => $id, 'dryRun' => true])['dry_run']);
    }

    /** A date in the past is rejected, also in a dry run. */
    public function testPastDateIsRejected(): void
    {
        $id = self::createSegmentEmail('Past', self::$segmentId);
        foreach ([true, false] as $dryRun) {
            self::assertStringStartsWith(
                'publishUp "2026-06-01T09:00:00+02:00" is in the past.',
                self::mcp(self::EMAILS_LIVE)->callWithForms('publish_email', ['id' => $id, 'publishUp' => '2026-06-01T09:00:00+02:00', 'dryRun' => $dryRun])->error()
            );
        }
        self::assertFalse(self::email($id)['isPublished']);
    }

    /**
     * With a notice period, a segment email starts at least that many minutes after the answer. A template email does not
     * wait.
     */
    public function testNoticePeriod(): void
    {
        $id         = self::createSegmentEmail('Notice', self::$segmentId);
        $startedId  = self::createSegmentEmail('Started before', self::$segmentId);
        $templateId = self::createEmailDraft(['name' => 'Notice template']);
        self::mautic()->execute('UPDATE emails SET publish_up = ? WHERE id = ?', '2026-06-01 09:00:00', $startedId);
        self::mautic()->setParameters(['kopexa_mcp_publish_notice_minutes' => 30]);
        try {
            $client   = self::mcp(self::EMAILS_LIVE);
            $session  = self::mcpWithForms();
            $error    = 'On this Mautic instance, a segment email starts at least 30 minutes after it is published. Set publishUp a few minutes later than that: the user also needs time to answer the form.';
            $tooEarly = ['id' => $id, 'publishUp' => date(DATE_ATOM, time() + 29 * 60)];
            self::assertSame($error, $client->callWithForms('publish_email', $tooEarly)->error());
            self::assertSame($error, $client->callWithForms('publish_email', ['id' => $id])->error());
            self::assertSame($error, $client->callWithForms('publish_email', ['id' => $startedId])->error());
            self::assertSame('Published.', self::publishEmail(['id' => $templateId])['message']);

            $lastMoment = time() + self::SECONDS_TO_OPEN_FORMS;
            $tooLate    = ['id' => $id, 'publishUp' => date(DATE_ATOM, $lastMoment + 30 * 60)];
            $answers    = self::answers($tooLate);
            self::assertSame($error, $session->callWithOpenForm('publish_email', $tooLate, self::confirmationAfter($lastMoment))->error());
            self::assertSame($error, $client->callWithForms('publish_email', $tooLate, $answers)->error());
            self::assertFalse(self::email($id)['isPublished']);

            self::assertSame('Published.', self::publishEmail(['id' => $id, 'publishUp' => date(DATE_ATOM, time() + 40 * 60)])['message']);
        } finally {
            self::mautic()->setParameters(['kopexa_mcp_publish_notice_minutes' => 0]);
        }
    }

    /** A date without an offset is in the time zone of the user, and the form shows that time zone. */
    public function testDateInTimeZoneOfUser(): void
    {
        $arguments = ['id' => self::createSegmentEmail('Time zone', self::$segmentId), 'publishUp' => '2030-07-01T09:00'];
        self::assertStringContainsString('Start: Monday 1 July 2030, 09:00 (UTC).', self::form($arguments)['message']);

        self::mautic()->execute('UPDATE users SET timezone = ? WHERE username = ?', 'Europe/Madrid', MauticInstallation::ADMIN_USERNAME);
        try {
            $message = self::form($arguments)['message'];
            self::publishEmail($arguments);
        } finally {
            self::mautic()->execute('UPDATE users SET timezone = ? WHERE username = ?', '', MauticInstallation::ADMIN_USERNAME);
        }

        self::assertStringContainsString('Start: Monday 1 July 2030, 09:00 (Europe/Madrid).', $message);
        self::assertSame('2030-07-01 07:00:00', self::mautic()->value('SELECT publish_up FROM emails WHERE id = ?', $arguments['id']));
    }

    /**
     * An email for people who unsubscribed, or for nobody, is not published.
     *
     * @param string $change the change that makes the email wrong
     * @param string $error  why it is rejected
     */
    #[TestWith(['UPDATE emails SET send_to_dnc = 1 WHERE id = ?', 'The segment email also goes to people who unsubscribed ("Send to unsubscribed contacts" is on).'])]
    #[TestWith(['DELETE FROM email_list_xref WHERE email_id = ?', 'The segment email has no segment.'])]
    public function testWrongRecipientsAreRejected(string $change, string $error): void
    {
        $id = self::createSegmentEmail('Wrong recipients', self::$segmentId);
        self::mautic()->execute($change, $id);

        self::assertStringStartsWith($error, self::mcp(self::EMAILS_LIVE)->callWithForms('publish_email', ['id' => $id])->error());
        self::assertFalse(self::email($id)['isPublished']);
    }

    /**
     * Returns the form publish_email shows.
     *
     * @param array<string, mixed> $arguments the arguments of the call
     *
     * @return array<string, mixed> its message and fields
     */
    private static function form(array $arguments): array
    {
        $forms = self::mcp(self::EMAILS_LIVE)->callWithForms('publish_email', $arguments)->forms();
        self::assertCount(1, $forms);

        return reset($forms);
    }

    /**
     * Returns the answer of a user who ticks the box too late, for callWithOpenForm().
     *
     * @param int $time the moment that has to pass first
     *
     * @return callable(): array<string, mixed> waits and returns the answer
     */
    private static function confirmationAfter(int $time): callable
    {
        return static function () use ($time): array {
            time_sleep_until($time + 1);

            return ['result' => self::CONFIRMATION];
        };
    }

    /**
     * Returns the steps of a campaign that sends one email.
     *
     * @param int $emailId the email
     *
     * @return list<array<string, mixed>> the steps
     */
    private static function sendSteps(int $emailId): array
    {
        return [['key' => 'mail', 'type' => 'email.send', 'properties' => ['email' => $emailId, 'email_type' => 'marketing']]];
    }

    /**
     * Returns a client with a session that shows forms.
     *
     * @return McpClient the client of the administrator
     */
    private static function mcpWithForms(): McpClient
    {
        $signIn = new SignIn(self::mautic(), MauticInstallation::ADMIN_USERNAME, MauticInstallation::ADMIN_PASSWORD);

        return new McpClient(self::mautic()->http, self::mautic()->baseUrl, $signIn->accessToken(self::EMAILS_LIVE), ['elicitation' => new \stdClass()]);
    }
}
