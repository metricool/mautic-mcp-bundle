<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\Depends;

/**
 * A campaign from the draft to changes while it runs. Mautic itself runs it.
 */
final class CampaignTest extends FunctionalTestCase
{
    private static int $segmentId;
    private static int $emailId;

    /** Creates the segment and the published email of the campaign. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$segmentId = self::createSegment('Campaign segment');
        self::$emailId   = self::createEmailDraft(['name' => 'Campaign email', 'html' => '<html><body><p>Hi</p>{unsubscribe_text}</body></html>']);
        self::publish('emails', self::$emailId);
    }

    /** Segments are found by name. */
    public function testListSegments(): void
    {
        self::assertSame(self::$segmentId, self::mcp(self::WRITE)->data('list_segments', ['search' => 'Campaign segment'])['segments'][0]['id']);
    }

    /** The step types have their actions and decisions. */
    public function testStepTypes(): void
    {
        $types = self::mcp(self::WRITE)->data('list_campaign_step_types');

        self::assertContains('email.send', array_column($types['actions'], 'type'));
        self::assertContains('email.open', array_column($types['decisions'], 'type'));
    }

    /** A step type is described with the properties of its form. */
    public function testStepTypeHasItsProperties(): void
    {
        $description = self::mcp(self::WRITE)->data('describe_campaign_step_type', ['type' => 'email.send']);

        self::assertContains('email', array_column($description['properties'], 'name'));
    }

    /**
     * A new campaign is an unpublished draft with its segment.
     *
     * @return int the campaign
     */
    public function testDraftIsUnpublished(): int
    {
        $campaignId = self::mcp(self::WRITE)->data('create_campaign_draft', ['name' => 'Welcome', 'segmentIds' => [self::$segmentId]])['id'];
        $campaign   = self::mcp(self::WRITE)->data('get_campaign', ['id' => $campaignId]);

        self::assertSame(self::$segmentId, $campaign['segments'][0]['id']);
        self::assertFalse($campaign['published']);

        return $campaignId;
    }

    /**
     * Four steps with branches and a wait are saved for Mautic's builder.
     *
     * @param int $campaignId the campaign
     *
     * @return int the campaign
     */
    #[Depends('testDraftIsUnpublished')]
    public function testStepsAreSaved(int $campaignId): int
    {
        $saved = self::mcp(self::WRITE)->data('set_campaign_steps', ['id' => $campaignId, 'steps' => [
            ['key' => 'welcome', 'type' => 'email.send', 'properties' => self::emailProperties()],
            ['key' => 'opened', 'type' => 'email.open', 'parent' => 'welcome'],
            ['key' => 'engaged', 'type' => 'lead.changepoints', 'parent' => 'opened', 'path' => 'yes', 'properties' => ['points' => 10]],
            ['key' => 'reminder', 'type' => 'email.send', 'parent' => 'opened', 'path' => 'no', 'wait' => ['interval' => 3, 'unit' => 'd'], 'properties' => self::emailProperties()],
        ]]);
        $campaign  = self::campaign($campaignId);
        $reminders = array_filter($campaign['events'], static fn (array $event): bool => null !== $event['name']
            && 'email.send' === $event['type'] && 'no' === $event['decisionPath'] && 'interval' === $event['triggerMode'] && 3 === $event['triggerInterval']);
        $newNodes = array_filter($campaign['canvasSettings']['nodes'], static fn (array $node): bool => str_starts_with((string) $node['id'], 'new'));

        self::assertCount(4, $saved['steps']);
        self::assertCount(4, $campaign['events']);
        self::assertCount(1, $reminders);
        self::assertSame([], $newNodes);
        self::assertCount(4, $campaign['canvasSettings']['connections']);
        self::assertFalse($campaign['isPublished']);

        return $campaignId;
    }

    /**
     * Steps that break a rule are rejected and the saved ones stay.
     *
     * @param int $campaignId the campaign
     */
    #[Depends('testStepsAreSaved')]
    public function testInvalidStepsAreRejected(int $campaignId): void
    {
        $noWait = self::mcp(self::WRITE)->error('set_campaign_steps', ['id' => $campaignId, 'steps' => [
            ['key' => 'a', 'type' => 'email.send', 'properties' => ['email' => self::$emailId]],
            ['key' => 'b', 'type' => 'email.open', 'parent' => 'a'],
            ['key' => 'c', 'type' => 'email.send', 'parent' => 'b', 'path' => 'no', 'properties' => ['email' => self::$emailId]],
        ]]);
        $openFirst = self::mcp(self::WRITE)->error('set_campaign_steps', ['id' => $campaignId, 'steps' => [['key' => 'x', 'type' => 'email.open']]]);

        self::assertStringContainsString('set "wait"', $noWait);
        self::assertStringContainsString('cannot be the first step', $openFirst);
        self::assertCount(4, self::campaign($campaignId)['events']);
    }

    /**
     * Mautic's campaign job runs the steps for a contact.
     *
     * @param int $campaignId the campaign
     *
     * @return array{id: int, welcome: string, reminder: string} the running campaign and two of its steps
     */
    #[Depends('testStepsAreSaved')]
    public function testMauticRunsTheSteps(int $campaignId): array
    {
        self::addToSegment(self::$segmentId, self::createContact(['email' => 'flow@example.com', 'firstname' => 'Flow']));
        self::publish('campaigns', $campaignId);

        self::assertMatchesRegularExpression('/[1-9]\d* total events? (were|was) executed/', self::runCampaign($campaignId));

        $campaign = self::mcp(self::WRITE)->data('get_campaign', ['id' => $campaignId]);
        $steps    = array_column($campaign['steps'], null, 'key');
        $first    = array_values(array_filter($steps, static fn (array $step): bool => null === ($step['parent'] ?? null)))[0];
        $reminder = array_values(array_filter($steps, static fn (array $step): bool => 'no' === ($step['path'] ?? null)))[0];

        self::assertTrue($campaign['published']);
        self::assertCount(4, $steps);
        self::assertSame(1, $first['contacts']['executed']);
        foreach ($campaign['steps'] as $step) {
            self::assertMatchesRegularExpression('/^\d+$/', $step['key']);
        }

        return ['id' => $campaignId, 'welcome' => $first['key'], 'reminder' => $reminder['key']];
    }

    /**
     * The statistics count the email the campaign sent.
     *
     * @param array{id: int, welcome: string, reminder: string} $running the running campaign
     */
    #[Depends('testMauticRunsTheSteps')]
    public function testEmailStats(array $running): void
    {
        $stats = self::mcp(self::WRITE)->data('get_email_stats', ['id' => self::$emailId]);

        self::assertSame(1, $stats['sent']);
        self::assertIsArray($stats['links']);
    }

    /**
     * A running campaign is locked without its own scope.
     *
     * @param array{id: int, welcome: string, reminder: string} $running the running campaign
     */
    #[Depends('testMauticRunsTheSteps')]
    public function testRunningCampaignIsLocked(array $running): void
    {
        $change = ['campaignId' => $running['id'], 'key' => $running['reminder'], 'wait' => ['interval' => 5, 'unit' => 'd']];

        self::assertStringContainsString('needs the permission "mcp:campaigns:live"', self::mcp(self::WRITE)->error('update_campaign_step', $change));
        self::assertFalse(self::mcp(self::WRITE)->data('update_campaign_step', $change + ['dryRun' => true])['live_effects']['save_allowed']);
    }

    /**
     * Saving the steps as they were read changes nothing.
     *
     * @param array{id: int, welcome: string, reminder: string} $running the running campaign
     */
    #[Depends('testMauticRunsTheSteps')]
    public function testSavingTheSameStepsChangesNothing(array $running): void
    {
        $steps   = self::editableSteps(self::mcp(self::WRITE)->data('get_campaign', ['id' => $running['id']])['steps']);
        $changes = self::mcp(self::CAMPAIGNS_LIVE)->data('set_campaign_steps', ['id' => $running['id'], 'steps' => $steps])['changes'];

        self::assertSame([0, 0, 0, 4], [count($changes['added']), count($changes['changed']), count($changes['removed']), count($changes['unchanged'])]);
    }

    /**
     * A step of a running campaign changes in place, with a warning about the emails it sends.
     *
     * @param array{id: int, welcome: string, reminder: string} $running the running campaign
     *
     * @return array{id: int, welcome: string, reminder: string} the running campaign
     */
    #[Depends('testMauticRunsTheSteps')]
    public function testStepOfRunningCampaignIsUpdated(array $running): array
    {
        $updated = self::mcp(self::CAMPAIGNS_LIVE)->data('update_campaign_step', ['campaignId' => $running['id'], 'key' => $running['reminder'], 'wait' => ['interval' => 5, 'unit' => 'd']]);
        $steps   = array_column($updated['steps'], null, 'key');
        $name    = $updated['changes']['changed'][0]['name'];
        $effects = $updated['live_effects'];

        self::assertEquals([['key' => $running['reminder'], 'name' => $name, 'fields' => ['wait']]], $updated['changes']['changed']);
        self::assertEquals(['interval' => 5, 'unit' => 'd'], $steps[$running['reminder']]['wait']);
        self::assertTrue($updated['published']);
        self::assertGreaterThanOrEqual(1, $effects['contacts_in_campaign']);
        self::assertEquals([['key' => $running['reminder'], 'type' => 'email.send', 'name' => $effects['outbound_steps'][0]['name'], 'change' => 'changed']], $effects['outbound_steps']);
        self::assertStringContainsString('Confirm with the user', $effects['warning']);

        return $running;
    }

    /**
     * A step is added to a running campaign.
     *
     * @param array{id: int, welcome: string, reminder: string} $running the running campaign
     *
     * @return array{id: int, welcome: string, reminder: string, bonus: string} the running campaign with the new step
     */
    #[Depends('testStepOfRunningCampaignIsUpdated')]
    public function testStepIsAddedToRunningCampaign(array $running): array
    {
        $added = self::mcp(self::CAMPAIGNS_LIVE)->data('add_campaign_step', ['campaignId' => $running['id'], 'step' => [
            'key' => 'bonus', 'type' => 'lead.changepoints', 'parent' => $running['reminder'], 'properties' => ['points' => 5],
        ]]);
        $bonus = array_values(array_filter($added['steps'], static fn (array $step): bool => $running['reminder'] === ($step['parent'] ?? null)))[0]['key'];

        self::assertCount(1, $added['changes']['added']);
        self::assertCount(5, $added['steps']);
        self::assertMatchesRegularExpression('/^\d+$/', $bonus);

        return $running + ['bonus' => $bonus];
    }

    /**
     * A step of a running campaign cannot move to another parent.
     *
     * @param array{id: int, welcome: string, reminder: string, bonus: string} $running the running campaign
     */
    #[Depends('testStepIsAddedToRunningCampaign')]
    public function testStepOfRunningCampaignCannotMove(array $running): void
    {
        $steps = self::editableSteps(self::mcp(self::WRITE)->data('get_campaign', ['id' => $running['id']])['steps']);
        foreach ($steps as &$step) {
            if ($running['reminder'] === $step['key']) {
                $step['parent'] = $running['welcome'];
                unset($step['path']);
            }
        }
        unset($step);

        self::assertStringContainsString('cannot be moved', self::mcp(self::CAMPAIGNS_LIVE)->error('set_campaign_steps', ['id' => $running['id'], 'steps' => $steps]));
    }

    /**
     * A step is removed only without following steps and with a confirmation.
     *
     * @param array{id: int, welcome: string, reminder: string, bonus: string} $running the running campaign
     *
     * @return array{id: int, welcome: string, reminder: string, bonus: string} the running campaign
     */
    #[Depends('testStepIsAddedToRunningCampaign')]
    public function testRemovingStepNeedsConfirmation(array $running): array
    {
        $bonus = ['campaignId' => $running['id'], 'key' => $running['bonus']];
        $dry   = self::mcp(self::CAMPAIGNS_LIVE)->data('remove_campaign_step', $bonus + ['dryRun' => true]);

        self::assertStringContainsString('has following steps', self::mcp(self::CAMPAIGNS_LIVE)->error('remove_campaign_step', ['campaignId' => $running['id'], 'key' => $running['reminder']]));
        self::assertStringContainsString('allow_deletions', self::mcp(self::CAMPAIGNS_LIVE)->error('remove_campaign_step', $bonus));
        self::assertTrue($dry['dry_run']);
        self::assertSame($running['bonus'], $dry['changes']['removed'][0]['key']);
        self::assertArrayHasKey('contacts_scheduled', $dry['changes']['removed'][0]);
        self::assertCount(5, self::campaign($running['id'])['events']);

        return $running;
    }

    /**
     * A confirmed removal sends the waiting contacts to another step, and the campaign keeps running.
     *
     * @param array{id: int, welcome: string, reminder: string, bonus: string} $running the running campaign
     *
     * @return array{id: int, welcome: string, reminder: string, bonus: string} the running campaign
     */
    #[Depends('testRemovingStepNeedsConfirmation')]
    public function testStepIsRemovedFromRunningCampaign(array $running): array
    {
        $removed = self::mcp(self::CAMPAIGNS_LIVE)->data('remove_campaign_step', [
            'campaignId' => $running['id'], 'key' => $running['bonus'], 'confirm' => true, 'redirectTo' => $running['reminder'],
        ]);
        $event = self::mautic()->rows('SELECT deleted, redirect_event_id FROM campaign_events WHERE id = ?', $running['bonus'])[0];

        self::assertCount(1, $removed['changes']['removed']);
        self::assertCount(4, $removed['steps']);
        self::assertNotNull($event['deleted']);
        self::assertSame((int) $running['reminder'], (int) $event['redirect_event_id']);
        self::assertStringContainsString('executed', self::runCampaign($running['id']));

        return $running;
    }

    /**
     * The operator can lock running campaigns for everybody.
     *
     * @param array{id: int, welcome: string, reminder: string, bonus: string} $running the running campaign
     */
    #[Depends('testStepIsRemovedFromRunningCampaign')]
    public function testOperatorCanLockRunningCampaigns(array $running): void
    {
        $client = self::mcp(self::CAMPAIGNS_LIVE);
        self::mautic()->setParameters(['kopexa_mcp_live_campaign_edits' => false]);
        try {
            $error = $client->error('update_campaign_step', ['campaignId' => $running['id'], 'key' => $running['reminder'], 'wait' => ['interval' => 6, 'unit' => 'd']]);
        } finally {
            self::mautic()->setParameters(['kopexa_mcp_live_campaign_edits' => true]);
        }

        self::assertStringContainsString('disabled on this Mautic instance', $error);
    }

    /**
     * Returns the campaign as Mautic's API shows it.
     *
     * @param int $id the campaign
     *
     * @return array<string, mixed> its data
     */
    private static function campaign(int $id): array
    {
        return self::mautic()->api('GET', 'campaigns/'.$id)['campaign'];
    }

    /**
     * Returns the properties of a step that sends the email.
     *
     * @return array{email: int, email_type: string} the properties
     */
    private static function emailProperties(): array
    {
        return ['email' => self::$emailId, 'email_type' => 'marketing'];
    }
}
