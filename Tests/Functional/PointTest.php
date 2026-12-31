<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\Depends;

/**
 * Lead scoring: point groups, actions, triggers and the points of a contact.
 */
final class PointTest extends FunctionalTestCase
{
    private const PRICING_PAGE = 'https://www.kopexa.com/de/preise*';

    /**
     * A point group is created and listed.
     *
     * @return int the group
     */
    public function testCreatePointGroup(): int
    {
        $groupId = self::mcp(self::WRITE)->data('create_point_group', ['name' => 'Produktinteresse', 'description' => 'Smoke'])['id'];

        self::assertSame(1, array_count_values(array_column(self::mcp(self::READ)->data('list_point_groups')['groups'], 'id'))[$groupId]);

        return $groupId;
    }

    /** The types of point actions come from Mautic, with their settings. */
    public function testPointActionTypes(): void
    {
        $types    = array_column(self::mcp(self::READ)->data('list_point_action_types')['types'], 'type');
        $settings = array_column(self::mcp(self::READ)->data('describe_point_action_type', ['type' => 'url.hit'])['properties'], null, 'name');

        self::assertContains('url.hit', $types);
        self::assertContains('form.submit', $types);
        self::assertTrue($settings['page_url']['required']);
    }

    /**
     * A point action needs its settings, starts unpublished and can be changed.
     *
     * @param int $groupId its group
     */
    #[Depends('testCreatePointGroup')]
    public function testPointAction(int $groupId): void
    {
        $missing = self::mcp(self::WRITE)->error('create_point_action', ['name' => 'x', 'type' => 'url.hit', 'delta' => 5, 'properties' => new \stdClass()]);
        $action  = self::mcp(self::WRITE)->data('create_point_action', [
            'name' => 'Preisseite besucht', 'type' => 'url.hit', 'delta' => 20, 'groupId' => $groupId, 'properties' => ['page_url' => self::PRICING_PAGE],
        ]);

        self::assertStringContainsString('required setting(s) missing: page_url', $missing);
        self::assertFalse($action['published']);
        self::assertSame($groupId, $action['group']['id']);
        self::assertSame(self::PRICING_PAGE, $action['properties']['page_url']);
        self::assertSame(25, self::mcp(self::WRITE)->data('update_point_action', ['id' => $action['id'], 'delta' => 25])['delta']);
    }

    /** The trigger events that send something are marked. */
    public function testTriggerEventTypes(): void
    {
        $types = array_column(self::mcp(self::READ)->data('list_point_trigger_event_types')['types'], null, 'type');

        self::assertTrue($types['email.send_to_user']['outbound']);
        self::assertFalse($types['lead.changetags']['outbound']);
    }

    /**
     * A point trigger starts unpublished, with its tags by name.
     *
     * @param int $groupId its group
     *
     * @return int the trigger
     */
    #[Depends('testCreatePointGroup')]
    public function testCreatePointTrigger(int $groupId): int
    {
        $trigger = self::mcp(self::WRITE)->data('create_point_trigger', [
            'name'    => 'Sales-ready',
            'points'  => 50,
            'groupId' => $groupId,
            'events'  => [['type' => 'lead.changetags', 'name' => 'Tag sales-ready', 'properties' => ['add_tags' => ['sales-ready']]]],
        ]);

        self::assertFalse($trigger['published']);
        self::assertSame(['sales-ready'], $trigger['events'][0]['properties']['add_tags']);

        return $trigger['id'];
    }

    /**
     * Mautic fires the published trigger when a contact gets enough points, and a dry run names it first.
     *
     * @param int $groupId   the group
     * @param int $triggerId the trigger
     *
     * @return int the contact
     */
    #[Depends('testCreatePointGroup')]
    #[Depends('testCreatePointTrigger')]
    public function testPointsFireTheTrigger(int $groupId, int $triggerId): int
    {
        self::publish('points/triggers', $triggerId);
        $contactId  = self::createContact(['email' => 'scoring@example.com']);
        $points     = ['contactId' => $contactId, 'points' => 60, 'groupId' => $groupId, 'reason' => 'Webinar'];
        $dry        = self::mcp(self::CONTACTS_WRITE)->data('adjust_contact_points', $points + ['dryRun' => true]);
        $tagsBefore = array_column(self::contact($contactId)['tags'], 'tag');
        self::mcp(self::CONTACTS_WRITE)->data('adjust_contact_points', $points);
        $groups = array_column(self::mcp(self::READ)->data('get_contact', ['id' => $contactId])['point_groups'], 'score', 'id');

        self::assertTrue($dry['dry_run']);
        self::assertSame(60, $dry['points']['after']);
        self::assertSame([$triggerId], array_column($dry['triggers'], 'id'));
        self::assertNotContains('sales-ready', $tagsBefore);
        self::assertSame(60, $groups[$groupId]);
        self::assertContains('sales-ready', array_column(self::contact($contactId)['tags'], 'tag'));

        return $contactId;
    }

    /**
     * The total score is set to a value.
     *
     * @param int $contactId the contact
     */
    #[Depends('testPointsFireTheTrigger')]
    public function testSetTotalScore(int $contactId): void
    {
        $score = self::mcp(self::CONTACTS_WRITE)->data('adjust_contact_points', ['contactId' => $contactId, 'points' => -5, 'operator' => 'set']);

        self::assertSame(-5, $score['points']['after']);
        self::assertSame(-5, self::contact($contactId)['points']);
    }

    /**
     * A published trigger is locked without the scope for live changes.
     *
     * @param int $triggerId the trigger
     */
    #[Depends('testCreatePointTrigger')]
    #[Depends('testPointsFireTheTrigger')]
    public function testPublishedTriggerIsLocked(int $triggerId): void
    {
        $change = ['id' => $triggerId, 'points' => 40];
        $dry    = self::mcp(self::WRITE)->data('update_point_trigger', $change + ['dryRun' => true]);

        self::assertFalse($dry['live_effects']['save_allowed']);
        self::assertSame(1, $dry['live_effects']['contacts_at_score']);
        self::assertSame(40, $dry['after']['points']);
        self::assertStringContainsString('needs the permission "mcp:campaigns:live"', self::mcp(self::WRITE)->error('update_point_trigger', $change));

        $updated = self::mcp(self::CAMPAIGNS_LIVE)->data('update_point_trigger', $change);
        self::assertSame(40, $updated['points']);
        self::assertTrue($updated['published']);
    }
}
