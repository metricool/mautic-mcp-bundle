<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * With the parameter kopexa_mcp_live_segment_edits off, update_segment does not change a segment that a published email
 * or campaign uses.
 */
final class SegmentLockTest extends FunctionalTestCase
{
    private const FILTERS = [['field' => 'city', 'operator' => '=', 'value' => 'Kiel']];

    private static int $usedSegmentId;

    /** Switches the parameter off, and creates a segment that a published email uses. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::mautic()->setParameters(['kopexa_mcp_live_segment_edits' => false]);
        self::$usedSegmentId = self::createDynamicSegment('Used', self::FILTERS);
        self::publish('emails', self::createSegmentEmail('Newsletter', self::$usedSegmentId));
    }

    /** Switches the parameter on again for the other tests. */
    public static function tearDownAfterClass(): void
    {
        self::mautic()->setParameters(['kopexa_mcp_live_segment_edits' => true]);
    }

    /**
     * The segment of a published email does not change.
     *
     * @param array<string, mixed> $change the change
     */
    #[DataProvider('changes')]
    public function testSegmentOfPublishedEmailDoesNotChange(array $change): void
    {
        $savedSegment = self::savedSegment(self::$usedSegmentId);

        $error = self::updateError(self::$usedSegmentId, $change);

        self::assertStringStartsWith('Nothing was changed: the published email "Newsletter" uses this segment, directly or through another segment. Offer the user a new segment instead (create_segment).', $error);
        self::assertStringEndsWith('/s/segments/view/'.self::$usedSegmentId, $error);
        self::assertSame($savedSegment, self::savedSegment(self::$usedSegmentId));
    }

    /**
     * Returns changes to a segment.
     *
     * @return array<string, array{array<string, mixed>}> the arguments of update_segment
     */
    public static function changes(): array
    {
        return [
            'filters'     => [['filters' => [['field' => 'city', 'operator' => '=', 'value' => 'Hamburg']]]],
            'no filters'  => [['filters' => []]],
            'name'        => [['name' => 'Changed']],
            'description' => [['description' => 'Changed']],
            'dry run'     => [['name' => 'Changed', 'dryRun' => true]],
        ];
    }

    /** The segment of an email changes until the email is published. */
    public function testSegmentOfDraftEmailChanges(): void
    {
        $segmentId = self::createSegment('Of a draft');
        $emailId   = self::createSegmentEmail('Draft', $segmentId);

        self::update($segmentId, ['name' => 'Changed']);
        self::publish('emails', $emailId);

        self::assertStringContainsString('the published email "Draft" uses', self::updateError($segmentId, ['name' => 'Changed again']));
        self::assertSame('Changed', self::savedSegment($segmentId)['name']);
    }

    /** A segment that a published email leaves out does not change: fewer members in it are more recipients. */
    public function testExcludedSegmentDoesNotChange(): void
    {
        $segmentId = self::createSegment('Left out');
        $emailId   = self::createSegmentEmail('With an exclusion', self::createSegment('Included'));
        self::mautic()->execute('INSERT INTO email_list_excluded (email_id, leadlist_id) VALUES (?, ?)', $emailId, $segmentId);
        self::publish('emails', $emailId);

        self::assertStringContainsString('the published email "With an exclusion" uses', self::updateError($segmentId, ['name' => 'Changed']));
    }

    /** A segment whose contacts get other content in an email changes until the email is published. */
    public function testSegmentOfDynamicContentDoesNotChange(): void
    {
        $segmentId = self::createSegment('Gets other content');
        $emailId   = self::createEmailDraft(['name' => 'With dynamic content']);
        self::mautic()->api('PATCH', sprintf('emails/%d/edit', $emailId), ['dynamicContent' => [[
            'tokenName' => 'Offer',
            'content'   => 'For all',
            'filters'   => [
                ['content' => 'For Kiel', 'filters' => [self::dynamicContentFilter('city', 'text', '=', 'Kiel')]],
                ['content' => 'For members', 'filters' => [self::dynamicContentFilter('leadlist', 'leadlist', 'in', [$segmentId])]],
            ],
        ]]]);

        self::update($segmentId, ['name' => 'Changed']);
        self::publish('emails', $emailId);

        self::assertStringContainsString('the published email "With dynamic content" uses', self::updateError($segmentId, ['name' => 'Changed again']));
        self::assertSame('Changed', self::savedSegment($segmentId)['name']);
    }

    /** The segment whose contacts enter a campaign changes until the campaign is published. */
    public function testSegmentOfPublishedCampaignDoesNotChange(): void
    {
        $segmentId  = self::createSegment('Of a campaign');
        $campaignId = self::mcp(self::WRITE)->data('create_campaign_draft', ['name' => 'Onboarding', 'segmentIds' => [$segmentId]])['id'];

        self::update($segmentId, ['name' => 'Changed']);
        self::publish('campaigns', $campaignId);

        self::assertStringContainsString('the published campaign "Onboarding" uses', self::updateError($segmentId, ['name' => 'Changed again']));
        self::assertSame('Changed', self::savedSegment($segmentId)['name']);
    }

    /** A segment that a step of a campaign checks changes until the campaign is published. */
    public function testSegmentOfCampaignConditionDoesNotChange(): void
    {
        $segmentId  = self::createSegment('Checked by a step');
        $campaignId = self::mcp(self::WRITE)->data('create_campaign_draft', ['name' => 'With a condition', 'segmentIds' => [self::createSegment('Source')]])['id'];
        self::mcp(self::WRITE)->data('set_campaign_steps', ['id' => $campaignId, 'steps' => [
            ['key' => 'is_member', 'type' => 'lead.segments', 'properties' => ['segments' => [$segmentId]]],
        ]]);

        self::update($segmentId, ['name' => 'Changed']);
        self::publish('campaigns', $campaignId);

        self::assertStringContainsString('the published campaign "With a condition" uses', self::updateError($segmentId, ['name' => 'Changed again']));
        self::assertSame('Changed', self::savedSegment($segmentId)['name']);
    }

    /** A segment does not change when a published email uses it through the filters of other segments. */
    public function testSegmentInFiltersOfUsedSegmentDoesNotChange(): void
    {
        $baseId   = self::createDynamicSegment('Base', self::FILTERS);
        $middleId = self::createDynamicSegment('Middle', [['field' => 'leadlist', 'operator' => 'in', 'value' => [$baseId]]]);
        $topId    = self::createDynamicSegment('Top', [['field' => 'leadlist', 'operator' => '!in', 'value' => [$middleId]]]);

        self::update($baseId, ['name' => 'Changed']);
        self::publish('emails', self::createSegmentEmail('Through two segments', $topId));

        self::assertStringContainsString('the published email "Through two segments" uses', self::updateError($baseId, ['name' => 'Changed again']));
        self::assertSame('Changed', self::savedSegment($baseId)['name']);
    }

    /** The answer has no name of an email or campaign that the user may not see. */
    public function testHiddenEmailAndCampaignAreNotNamed(): void
    {
        $campaignSegmentId = self::createSegment('Of a hidden campaign');
        $stepSegmentId     = self::createSegment('Checked by a hidden campaign');
        $campaignId        = self::mcp(self::WRITE)->data('create_campaign_draft', ['name' => 'Hidden', 'segmentIds' => [$campaignSegmentId]])['id'];
        self::mcp(self::WRITE)->data('set_campaign_steps', ['id' => $campaignId, 'steps' => [
            ['key' => 'is_member', 'type' => 'lead.segments', 'properties' => ['segments' => [$stepSegmentId]]],
        ]]);
        self::publish('campaigns', $campaignId);
        $editor = self::mcpWithRole([
            'kopexa_mcp:tools'   => ['segments'],
            'lead:lists'         => ['viewother', 'editother'],
            'email:emails'       => ['viewown'],
            'campaign:campaigns' => ['viewown'],
        ], self::CONTACTS_WRITE);

        $errors = array_map(
            static fn (int $segmentId): string => $editor->error('update_segment', ['id' => $segmentId, 'name' => 'Changed']),
            [self::$usedSegmentId, $campaignSegmentId, $stepSegmentId]
        );

        self::assertStringStartsWith('Nothing was changed: a published email uses this segment, ', $errors[0]);
        self::assertStringStartsWith('Nothing was changed: a published campaign uses this segment, ', $errors[1]);
        self::assertStringStartsWith('Nothing was changed: a published campaign uses this segment, ', $errors[2]);
    }

    /** A segment whose filters use the segment of a published email changes: the email does not use it. */
    public function testSegmentWithFilterOnUsedSegmentChanges(): void
    {
        $segmentId = self::createDynamicSegment('Uses a used one', [['field' => 'leadlist', 'operator' => 'in', 'value' => [self::$usedSegmentId]]]);

        self::update($segmentId, ['filters' => self::FILTERS]);

        self::assertStringContainsString('Kiel', self::savedSegment($segmentId)['filters']);
    }

    /**
     * Creates a segment with filters through MCP.
     *
     * @param string                     $name    its name
     * @param list<array<string, mixed>> $filters its filters
     *
     * @return int its ID
     */
    private static function createDynamicSegment(string $name, array $filters): int
    {
        return self::mcp(self::CONTACTS_WRITE)->data('create_segment', ['name' => $name, 'filters' => $filters])['id'];
    }

    /**
     * Returns a filter of dynamic content, as Mautic's email page saves it.
     *
     * @param string           $field    the contact field
     * @param string           $type     its type
     * @param string           $operator the operator
     * @param string|list<int> $value    the value
     *
     * @return array<string, mixed> the filter
     */
    private static function dynamicContentFilter(string $field, string $type, string $operator, string|array $value): array
    {
        return ['glue' => 'and', 'field' => $field, 'object' => 'lead', 'type' => $type, 'operator' => $operator, 'filter' => $value, 'display' => ''];
    }

    /**
     * Changes a segment through MCP.
     *
     * @param int                  $segmentId the segment
     * @param array<string, mixed> $change    the change
     */
    private static function update(int $segmentId, array $change): void
    {
        self::mcp(self::CONTACTS_WRITE)->data('update_segment', ['id' => $segmentId] + $change);
    }

    /**
     * Tries to change a segment through MCP and returns the error.
     *
     * @param int                  $segmentId the segment
     * @param array<string, mixed> $change    the change
     *
     * @return string the error
     */
    private static function updateError(int $segmentId, array $change): string
    {
        return self::mcp(self::CONTACTS_WRITE)->error('update_segment', ['id' => $segmentId] + $change);
    }

    /**
     * Reads a segment from the database.
     *
     * @param int $segmentId the segment
     *
     * @return array<string, mixed> its name, description and filters
     */
    private static function savedSegment(int $segmentId): array
    {
        return self::mautic()->rows('SELECT name, description, filters FROM lead_lists WHERE id = ?', $segmentId)[0];
    }
}
