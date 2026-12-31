<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\Depends;

/**
 * Two realistic campaigns, built only through MCP and run by Mautic.
 *
 * Trial onboarding: opens, clicks, lead scoring, hand-over to sales and re-activation.
 * Webinar follow-up: two entry points, German and English branches, a stage change and a sales notification.
 */
final class CampaignScenarioTest extends FunctionalTestCase
{
    private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15';

    private static int $salesEmailId;

    /** Creates the internal email both campaigns send to sales. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$salesEmailId = self::createPublishedEmail('Intern – Sales-ready Lead', 'Neuer Sales-ready Lead aus dem Trial');
    }

    /**
     * The trial onboarding is saved with its 16 steps.
     *
     * @return array{id: int, segment: int, welcome: int} the campaign, its segment and its first email
     */
    public function testTrialOnboardingIsSaved(): array
    {
        $segmentId  = self::createSegment('Trial-Anmeldungen');
        $welcomeId  = self::createPublishedEmail('Trial 01 – Willkommen', 'Willkommen bei Kopexa – so starten Sie');
        $campaignId = self::mcp(self::WRITE)->data('create_campaign_draft', [
            'name'        => 'Trial-Onboarding (14 Tage)',
            'segmentIds'  => [$segmentId],
            'description' => 'Aktivierung, Lead-Scoring, Übergabe an den Vertrieb, Reaktivierung.',
        ])['id'];
        $flow  = ['id' => $campaignId, 'steps' => self::trialSteps($welcomeId, self::createSegment('Sales-ready'))];
        $dry   = self::mcp(self::WRITE)->data('set_campaign_steps', $flow + ['dryRun' => true]);
        $saved = self::mcp(self::WRITE)->data('set_campaign_steps', $flow);
        $again = self::mcp(self::WRITE)->data('set_campaign_steps', ['id' => $campaignId, 'steps' => self::editableSteps($saved['steps']), 'dryRun' => true]);

        $tagSteps      = array_values(array_filter($saved['steps'], static fn (array $step): bool => 'lead.changetags' === $step['type']));
        $emailsAfterNo = array_filter($saved['steps'], static fn (array $step): bool => 'no' === ($step['path'] ?? null) && 'email.send' === $step['type']);

        self::assertCount(16, $dry['changes']['added']);
        self::assertSame(['trial-aktiv', 'trial-kalt'], $dry['tags_to_create']);
        self::assertCount(16, $saved['steps']);
        self::assertSame(['trial-aktiv'], $tagSteps[0]['properties']['add_tags']);
        self::assertCount(3, $emailsAfterNo);
        self::assertCount(16, $again['changes']['unchanged']);

        return ['id' => $campaignId, 'segment' => $segmentId, 'welcome' => $welcomeId];
    }

    /**
     * A trial user who opens the welcome email takes the yes branch.
     *
     * @param array{id: int, segment: int, welcome: int} $trial the campaign
     */
    #[Depends('testTrialOnboardingIsSaved')]
    public function testOpenedEmailTakesTheYesBranch(array $trial): void
    {
        self::publish('campaigns', $trial['id']);
        $contactId = self::createContact(['email' => 'anna.trial@example.com', 'firstname' => 'Anna', 'country' => 'Germany']);
        self::addToSegment($trial['segment'], $contactId);
        self::runCampaign($trial['id']);

        $trackingHash = self::mautic()->value('SELECT tracking_hash FROM email_stats WHERE email_id = ? AND lead_id = ?', $trial['welcome'], $contactId);
        self::assertNotNull($trackingHash, 'Mautic did not send the welcome email.');

        self::mautic()->http->request('GET', self::mautic()->baseUrl.'/email/'.$trackingHash.'.gif', ['headers' => ['User-Agent' => self::BROWSER]])->getContent();
        self::mautic()->console('messenger:consume', 'email', 'hit', '--time-limit=8');
        self::runCampaign($trial['id']);

        $steps = array_column(self::mcp(self::WRITE)->data('get_campaign', ['id' => $trial['id']])['steps'], null, 'name');
        self::assertSame(['trial-aktiv'], array_column(self::contact($contactId)['tags'], 'tag'));
        self::assertSame(1, $steps['ISO-27001-Fahrplan']['contacts']['scheduled']);
    }

    /** The webinar follow-up is saved, and each contact gets the email of the own country. */
    public function testWebinarFollowUpBranchesByCountry(): void
    {
        $segmentId  = self::createSegment('Webinar NIS2 – Teilnehmer');
        $stageId    = self::mautic()->api('POST', 'stages/new', ['name' => 'MQL', 'weight' => 20, 'isPublished' => 1])['stage']['id'];
        $germanId   = self::createPublishedEmail('Webinar NIS2 – Danke (DE)', 'Danke für Ihre Teilnahme: Folien und Aufzeichnung');
        $englishId  = self::createPublishedEmail('Webinar NIS2 – Thanks (EN)', 'Thank you for joining: slides and recording', 'en');
        $campaignId = self::mcp(self::WRITE)->data('create_campaign_draft', ['name' => 'Webinar-Follow-up NIS2', 'segmentIds' => [$segmentId]])['id'];
        $saved      = self::mcp(self::WRITE)->data('set_campaign_steps', ['id' => $campaignId, 'steps' => self::webinarSteps($germanId, $englishId, $stageId)]);

        self::assertCount(13, $saved['steps']);
        self::assertCount(2, array_filter($saved['steps'], static fn (array $step): bool => null === ($step['parent'] ?? null)));

        self::publish('campaigns', $campaignId);
        self::addToSegment($segmentId, self::createContact(['email' => 'max.mueller@example.com', 'country' => 'Germany']));
        self::addToSegment($segmentId, self::createContact(['email' => 'jane.doe@example.com', 'country' => 'Ireland']));
        self::runCampaign($campaignId);

        self::assertSame(
            [['email' => 'jane.doe@example.com', 'email_id' => $englishId], ['email' => 'max.mueller@example.com', 'email_id' => $germanId]],
            self::mautic()->rows('SELECT l.email, s.email_id FROM email_stats s JOIN leads l ON l.id = s.lead_id WHERE s.email_id IN (?, ?) ORDER BY l.email', $germanId, $englishId)
        );
    }

    /**
     * Creates a template email through MCP and publishes it.
     *
     * @param string $name     its name
     * @param string $subject  its subject
     * @param string $language its language
     *
     * @return int its ID
     */
    private static function createPublishedEmail(string $name, string $subject, string $language = 'de'): int
    {
        $id = self::createEmailDraft([
            'name'     => $name,
            'subject'  => $subject,
            'type'     => 'template',
            'language' => $language,
            'html'     => '<html><body><h1>'.$subject.'</h1><p><a href="https://kopexa.com/de">kopexa.com</a></p>{unsubscribe_text}</body></html>',
        ]);
        self::publish('emails', $id);

        return $id;
    }

    /**
     * Returns the steps of the trial onboarding.
     *
     * @param int $welcomeId      the email of the first step
     * @param int $salesSegmentId the segment for leads that are ready for sales
     *
     * @return list<array<string, mixed>> the steps
     */
    private static function trialSteps(int $welcomeId, int $salesSegmentId): array
    {
        $guideId    = self::createPublishedEmail('Trial 02 – ISO-27001-Fahrplan', 'Ihr Fahrplan zur ISO 27001 in 90 Tagen');
        $caseId     = self::createPublishedEmail('Trial 03 – Case Study', 'Wie ein Mittelständler NIS2 in 6 Wochen umsetzte');
        $demoId     = self::createPublishedEmail('Trial 04 – Demo', '15 Minuten: Ihre persönliche Kopexa-Demo');
        $reminderId = self::createPublishedEmail('Trial 05 – Erinnerung', 'Schon reingeschaut? Ihr Trial wartet');

        return [
            ['key' => 'welcome', 'type' => 'email.send', 'name' => 'Willkommens-Mail', 'properties' => self::marketingEmail($welcomeId)],
            ['key' => 'opened_welcome', 'type' => 'email.open', 'name' => 'Willkommen geöffnet?', 'parent' => 'welcome'],
            ['key' => 'tag_active', 'type' => 'lead.changetags', 'name' => 'Tag: trial-aktiv', 'parent' => 'opened_welcome', 'path' => 'yes', 'properties' => ['add_tags' => ['trial-aktiv']]],
            ['key' => 'guide', 'type' => 'email.send', 'name' => 'ISO-27001-Fahrplan', 'parent' => 'tag_active', 'wait' => ['interval' => 2, 'unit' => 'd'], 'properties' => self::marketingEmail($guideId)],
            ['key' => 'clicked_guide', 'type' => 'email.click', 'name' => 'Fahrplan geklickt?', 'parent' => 'guide'],
            ['key' => 'points_hot', 'type' => 'lead.changepoints', 'name' => '+20 Punkte (Interesse)', 'parent' => 'clicked_guide', 'path' => 'yes', 'properties' => ['points' => 20]],
            ['key' => 'is_hot', 'type' => 'lead.points', 'name' => 'Score ≥ 30?', 'parent' => 'points_hot', 'properties' => ['operator' => 'gte', 'score' => 30]],
            ['key' => 'sales_ready', 'type' => 'lead.changelist', 'name' => '→ Segment Sales-ready', 'parent' => 'is_hot', 'path' => 'yes', 'properties' => ['addToLists' => [$salesSegmentId]]],
            ['key' => 'notify_sales', 'type' => 'email.send.to.user', 'name' => 'Vertrieb benachrichtigen', 'parent' => 'sales_ready', 'properties' => ['useremail' => ['email' => self::$salesEmailId], 'user_id' => [1]]],
            ['key' => 'case_study', 'type' => 'email.send', 'name' => 'Case Study NIS2', 'parent' => 'is_hot', 'path' => 'no', 'wait' => ['interval' => 1, 'unit' => 'd'], 'properties' => self::marketingEmail($caseId)],
            ['key' => 'demo_offer', 'type' => 'email.send', 'name' => 'Demo anbieten', 'parent' => 'clicked_guide', 'path' => 'no', 'wait' => ['interval' => 4, 'unit' => 'd'], 'properties' => self::marketingEmail($demoId)],
            ['key' => 'reminder', 'type' => 'email.send', 'name' => 'Erinnerung', 'parent' => 'opened_welcome', 'path' => 'no', 'wait' => ['interval' => 3, 'unit' => 'd'], 'properties' => self::marketingEmail($reminderId)],
            ['key' => 'opened_reminder', 'type' => 'email.open', 'name' => 'Erinnerung geöffnet?', 'parent' => 'reminder'],
            ['key' => 'points_warm', 'type' => 'lead.changepoints', 'name' => '+5 Punkte', 'parent' => 'opened_reminder', 'path' => 'yes', 'properties' => ['points' => 5]],
            ['key' => 'tag_cold', 'type' => 'lead.changetags', 'name' => 'Tag: trial-kalt', 'parent' => 'opened_reminder', 'path' => 'no', 'wait' => ['interval' => 7, 'unit' => 'd'], 'properties' => ['add_tags' => ['trial-kalt'], 'remove_tags' => ['trial-aktiv']]],
            ['key' => 'leave', 'type' => 'campaign.addremovelead', 'name' => 'Aus Kampagne entfernen', 'parent' => 'tag_cold', 'properties' => ['removeFrom' => ['this']]],
        ];
    }

    /**
     * Returns the steps of the webinar follow-up.
     *
     * @param int $germanId  the German thank-you email
     * @param int $englishId the English thank-you email
     * @param int $stageId   the stage for contacts who click
     *
     * @return list<array<string, mixed>> the steps
     */
    private static function webinarSteps(int $germanId, int $englishId, int $stageId): array
    {
        $germanFollowUpId  = self::createPublishedEmail('Webinar NIS2 – Nachfass (DE)', 'Ihre NIS2-Checkliste zum Webinar');
        $englishFollowUpId = self::createPublishedEmail('Webinar NIS2 – Follow-up (EN)', 'Your NIS2 checklist from the webinar', 'en');

        return [
            ['key' => 'is_de', 'type' => 'lead.field_value', 'name' => 'Land = Deutschland?', 'properties' => ['field' => 'country', 'operator' => '=', 'value' => 'Germany']],
            ['key' => 'thanks_de', 'type' => 'email.send', 'name' => 'Danke (DE)', 'parent' => 'is_de', 'path' => 'yes', 'properties' => self::marketingEmail($germanId)],
            ['key' => 'click_de', 'type' => 'email.click', 'name' => 'Folien geklickt?', 'parent' => 'thanks_de'],
            ['key' => 'mql_de', 'type' => 'stage.change', 'name' => 'Stage → MQL', 'parent' => 'click_de', 'path' => 'yes', 'properties' => ['stage' => $stageId]],
            ['key' => 'follow_de', 'type' => 'email.send', 'name' => 'NIS2-Checkliste (DE)', 'parent' => 'click_de', 'path' => 'no', 'wait' => ['interval' => 5, 'unit' => 'd'], 'properties' => self::marketingEmail($germanFollowUpId)],
            ['key' => 'thanks_en', 'type' => 'email.send', 'name' => 'Thanks (EN)', 'parent' => 'is_de', 'path' => 'no', 'properties' => self::marketingEmail($englishId)],
            ['key' => 'click_en', 'type' => 'email.click', 'name' => 'Slides clicked?', 'parent' => 'thanks_en'],
            ['key' => 'mql_en', 'type' => 'stage.change', 'name' => 'Stage → MQL', 'parent' => 'click_en', 'path' => 'yes', 'properties' => ['stage' => $stageId]],
            ['key' => 'follow_en', 'type' => 'email.send', 'name' => 'NIS2 checklist (EN)', 'parent' => 'click_en', 'path' => 'no', 'wait' => ['interval' => 5, 'unit' => 'd'], 'properties' => self::marketingEmail($englishFollowUpId)],
            ['key' => 'pricing', 'type' => 'page.pagehit', 'name' => 'Preisseite besucht?', 'properties' => ['url' => '*kopexa.com/*/preise*']],
            ['key' => 'points', 'type' => 'lead.changepoints', 'name' => '+15 Punkte', 'parent' => 'pricing', 'path' => 'yes', 'properties' => ['points' => 15]],
            ['key' => 'tag_pricing', 'type' => 'lead.changetags', 'name' => 'Tag: preis-interesse', 'parent' => 'points', 'properties' => ['add_tags' => ['preis-interesse']]],
            ['key' => 'notify', 'type' => 'email.send.to.user', 'name' => 'Vertrieb informieren', 'parent' => 'tag_pricing', 'properties' => ['useremail' => ['email' => self::$salesEmailId], 'to_owner' => 1, 'user_id' => [1]]],
        ];
    }

    /**
     * Returns the properties of a step that sends a marketing email.
     *
     * @param int $emailId the email
     *
     * @return array{email: int, email_type: string} the properties
     */
    private static function marketingEmail(int $emailId): array
    {
        return ['email' => $emailId, 'email_type' => 'marketing'];
    }
}
