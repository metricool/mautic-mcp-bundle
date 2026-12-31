<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\Depends;

/**
 * Stages of contacts, and projects that group items.
 */
final class StageAndProjectTest extends FunctionalTestCase
{
    private static int $contactId;

    /** Creates the contact of the tests. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$contactId = self::createContact(['email' => 'stage@example.com']);
    }

    /**
     * A stage starts unpublished, with its own name and weight, and takes no contact yet.
     *
     * @return int the stage
     */
    public function testCreateStage(): int
    {
        $stage = self::mcp(self::WRITE)->data('create_stage', ['name' => 'SQL', 'weight' => 30, 'description' => 'Sales-qualified']);

        self::assertFalse($stage['published']);
        self::assertSame(30, $stage['weight']);
        self::assertStringContainsString('already exists', self::mcp(self::WRITE)->error('create_stage', ['name' => 'SQL']));
        self::assertStringContainsString('already has weight 30', self::mcp(self::WRITE)->error('create_stage', ['name' => 'Other', 'weight' => 30]));
        self::assertStringContainsString('not published', self::mcp(self::CONTACTS_WRITE)->error('set_contact_stage', ['contactId' => self::$contactId, 'stage' => 'SQL']));

        return $stage['id'];
    }

    /**
     * A segment filter on the stage name is saved with the stage ID.
     *
     * @param int $stageId the stage
     *
     * @return int the segment
     */
    #[Depends('testCreateStage')]
    public function testSegmentFilterOnStage(int $stageId): int
    {
        self::publish('stages', $stageId);
        $segmentId = self::mcp(self::CONTACTS_WRITE)->data('create_segment', ['name' => 'SQLs', 'filters' => [['field' => 'stage', 'operator' => '=', 'value' => 'SQL']]])['id'];

        self::assertMatchesRegularExpression(
            sprintf('/s:6:"filter";s:\d+:"%d"/', $stageId),
            self::mautic()->value('SELECT filters FROM lead_lists WHERE id = ?', $segmentId)
        );

        return $segmentId;
    }

    /**
     * A contact moves to a published stage, and a dry run names the segment on it first.
     *
     * @param int $stageId   the stage
     * @param int $segmentId the segment with a filter on it
     */
    #[Depends('testCreateStage')]
    #[Depends('testSegmentFilterOnStage')]
    public function testSetContactStage(int $stageId, int $segmentId): void
    {
        $move        = ['contactId' => self::$contactId, 'stage' => 'SQL'];
        $dry         = self::mcp(self::CONTACTS_WRITE)->data('set_contact_stage', $move + ['dryRun' => true]);
        $stageBefore = self::contact(self::$contactId)['stage'];
        self::mcp(self::CONTACTS_WRITE)->data('set_contact_stage', $move + ['reason' => 'Demo gebucht']);

        self::assertTrue($dry['dry_run']);
        self::assertContains($segmentId, array_column($dry['live_effects']['dynamic_segments_on_stage'], 'id'));
        self::assertNull($stageBefore);
        self::assertSame('SQL', self::contact(self::$contactId)['stage']['name']);
        self::assertSame(1, array_column(self::mcp(self::READ)->data('list_stages')['stages'], 'contacts', 'id')[$stageId]);
    }

    /**
     * Items are added to a project and removed from it.
     *
     * @param int $stageId the stage to add
     */
    #[Depends('testCreateStage')]
    public function testProject(int $stageId): void
    {
        $client    = self::mcp(self::WRITE);
        $triggerId = $client->data('create_point_trigger', [
            'name'   => 'Trigger of a project',
            'points' => 50,
            'events' => [['type' => 'lead.changetags', 'name' => 'Tag', 'properties' => ['add_tags' => ['project']]]],
        ])['id'];
        $projectId = $client->data('create_project', ['name' => 'Lead scoring', 'description' => 'Smoke'])['id'];
        $stages    = $client->data('add_to_project', ['projectId' => $projectId, 'type' => 'stage', 'ids' => [$stageId]]);
        $triggers  = $client->data('add_to_project', ['projectId' => $projectId, 'type' => 'pointtrigger', 'ids' => [$triggerId, 999999]]);
        $items     = self::mcp(self::READ)->data('get_project', ['id' => $projectId])['items'];

        self::assertCount(1, $stages['added']);
        self::assertCount(1, $triggers['added']);
        self::assertSame('not found', $triggers['skipped'][0]['reason']);
        self::assertSame($stageId, $items['stage'][0]['id']);
        self::assertSame($triggerId, $items['pointtrigger'][0]['id']);

        $client->data('remove_from_project', ['projectId' => $projectId, 'type' => 'stage', 'ids' => [$stageId]]);
        $projects = array_column(self::mcp(self::READ)->data('list_projects')['projects'], 'items', 'id');

        self::assertSame(0, $projects[$projectId]['stage'] ?? 0);
        self::assertStringContainsString('Unknown item type "contact"', $client->error('add_to_project', ['projectId' => $projectId, 'type' => 'contact', 'ids' => [self::$contactId]]));
    }

    /** While the contact tools are off, a project does not show its companies, and none is added or removed. */
    public function testProjectHidesCompaniesWithoutContactTools(): void
    {
        $companyId = self::mautic()->api('POST', 'companies/new', ['companyname' => 'Hidden GmbH'])['company']['id'];
        $projectId = self::mcp(self::WRITE)->data('create_project', ['name' => 'With a company'])['id'];
        $company   = ['projectId' => $projectId, 'type' => 'company', 'ids' => [$companyId]];
        self::mcp(self::WRITE)->data('add_to_project', $company);
        $itemsBefore = self::mcp(self::WRITE)->data('get_project', ['id' => $projectId])['items'];

        self::mautic()->setParameters(['kopexa_mcp_tool_groups' => ['projects']]);
        try {
            $client      = self::mcp(self::WRITE);
            $items       = $client->data('get_project', ['id' => $projectId])['items'];
            $projectList = $client->data('list_projects');
            $addError    = $client->error('add_to_project', $company);
            $removeError = $client->error('remove_from_project', $company);
        } finally {
            self::mautic()->setParameters(['kopexa_mcp_tool_groups' => []]);
        }

        self::assertSame('Hidden GmbH', $itemsBefore['company'][0]['name']);
        self::assertSame([], $items);
        self::assertSame([], array_column($projectList['projects'], 'items', 'id')[$projectId]);
        self::assertNotContains('company', $projectList['item_types']);
        self::assertStringContainsString('Unknown item type "company"', $addError);
        self::assertStringContainsString('Unknown item type "company"', $removeError);
    }
}
