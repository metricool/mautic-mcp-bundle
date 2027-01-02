<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Entity\Email;
use Mautic\LeadBundle\Entity\LeadList;
use Mcp\Exception\ToolCallException;

/**
 * What a change of segment membership sets in motion. Shared by the
 * contact and segment tools. With the parameter kopexa_mcp_live_segment_edits
 * off, segments that a published email or campaign uses do not change at all.
 */
class SegmentEffects
{
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $em,
        private readonly CoreParametersHelper $parameters,
        private readonly McpUserContext $auth,
    ) {
    }

    /**
     * Rejects a change to a segment in use when the parameter kopexa_mcp_live_segment_edits is off, and says what to do
     * instead. Call before anything else looks at the change.
     *
     * @param LeadList $segment the segment to change
     *
     * @throws ToolCallException when a published email or campaign uses the segment, also through another segment
     */
    public function requireEditable(LeadList $segment): void
    {
        if ($this->parameters->get('kopexa_mcp_live_segment_edits', true)) {
            return;
        }
        $segmentIds = $this->dependentSegmentIds((int) $segment->getId());
        $itemText   = $this->publishedEmailText($segmentIds) ?? $this->publishedCampaignText($segmentIds);
        if (null === $itemText) {
            return;
        }

        throw new ToolCallException(sprintf(
            'Nothing was changed: %s uses this segment, directly or through another segment. Offer the user a new segment instead (create_segment). On this Mautic instance, only a person can change this one, in Mautic: %s/s/segments/view/%d',
            $itemText,
            rtrim((string) $this->parameters->get('site_url'), '/'),
            $segment->getId()
        ));
    }

    /**
     * Returns a segment and all segments with a filter on it, also through other segments: their members change with it.
     *
     * @param int $segmentId the segment
     *
     * @return list<int> the IDs, its own first
     */
    private function dependentSegmentIds(int $segmentId): array
    {
        $rows = $this->em->createQuery(sprintf("SELECT segment.id, segment.filters FROM %s segment WHERE segment.filters LIKE '%%leadlist%%'", LeadList::class))->getArrayResult();

        $dependentIds = [];
        foreach ($rows as $row) {
            foreach ($this->filterSegmentIds($row['filters']) as $usedId) {
                $dependentIds[$usedId][] = (int) $row['id'];
            }
        }

        $segmentIds = [$segmentId];
        for ($i = 0; $i < count($segmentIds); ++$i) {
            $segmentIds = array_values(array_unique([...$segmentIds, ...$dependentIds[$segmentIds[$i]] ?? []]));
        }

        return $segmentIds;
    }

    /**
     * Returns the segments that the filters of a segment or of dynamic content use.
     *
     * @param array<mixed> $filters the filters
     *
     * @return list<int> the IDs
     */
    private function filterSegmentIds(array $filters): array
    {
        $segmentIds = [];
        foreach ($filters as $filter) {
            if ('leadlist' === ($filter['field'] ?? null)) {
                // Old segment filters and dynamic content have the value outside of "properties".
                $segmentIds = [...$segmentIds, ...array_values((array) ($filter['properties']['filter'] ?? $filter['filter'] ?? []))];
            }
        }

        return array_map(intval(...), $segmentIds);
    }

    /**
     * Returns the segments whose contacts get other content in an email. A rule for contacts in any segment or in none
     * names no segment.
     *
     * @param array<mixed> $dynamicContent the dynamic content of the email
     *
     * @return list<int> the IDs
     */
    private function dynamicContentSegmentIds(array $dynamicContent): array
    {
        $segmentIds = [];
        foreach ($dynamicContent as $slot) {
            foreach ($slot['filters'] ?? [] as $variant) {
                $segmentIds = [...$segmentIds, ...$this->filterSegmentIds($variant['filters'] ?? [])];
            }
        }

        return $segmentIds;
    }

    /**
     * Returns a text for a published email that goes to one of these segments, leaves one out, or has other content for
     * its contacts.
     *
     * @param list<int> $segmentIds the segments
     *
     * @return string|null the text, or null when there is no such email
     */
    private function publishedEmailText(array $segmentIds): ?string
    {
        $emails = $this->em->createQuery(sprintf(
            'SELECT DISTINCT email.id, email.name, email.createdBy FROM %s email LEFT JOIN email.lists included LEFT JOIN email.excludedLists excluded
             WHERE email.isPublished = true AND (included.id IN (:segmentIds) OR excluded.id IN (:segmentIds)) ORDER BY email.id DESC',
            Email::class
        ))->setParameter('segmentIds', $segmentIds)->setMaxResults(1)->getArrayResult();

        if ([] !== $emails) {
            return $this->itemText('email', 'email:emails', $emails[0]);
        }

        $emails = $this->em->createQuery(sprintf(
            "SELECT email.name, email.createdBy, email.dynamicContent FROM %s email
             WHERE email.isPublished = true AND email.dynamicContent LIKE '%%leadlist%%' ORDER BY email.id DESC",
            Email::class
        ))->getArrayResult();
        foreach ($emails as $email) {
            if ([] !== array_intersect($segmentIds, $this->dynamicContentSegmentIds($email['dynamicContent']))) {
                return $this->itemText('email', 'email:emails', $email);
            }
        }

        return null;
    }

    /**
     * Returns a text for a published campaign that takes its contacts from one of these segments, or has a step that
     * checks if a contact is in one.
     *
     * @param list<int> $segmentIds the segments
     *
     * @return string|null the text, or null when there is no such campaign
     */
    private function publishedCampaignText(array $segmentIds): ?string
    {
        $campaigns = $this->em->createQuery(sprintf(
            'SELECT DISTINCT campaign.id, campaign.name, campaign.createdBy FROM %s campaign JOIN campaign.lists source
             WHERE campaign.isPublished = true AND campaign.deleted IS NULL AND source.id IN (:segmentIds) ORDER BY campaign.id DESC',
            Campaign::class
        ))->setParameter('segmentIds', $segmentIds)->setMaxResults(1)->getArrayResult();
        if ([] !== $campaigns) {
            return $this->itemText('campaign', 'campaign:campaigns', $campaigns[0]);
        }

        $conditions = $this->em->createQuery(sprintf(
            "SELECT campaign.name, campaign.createdBy, step.properties FROM %s step JOIN step.campaign campaign
             WHERE step.type = 'lead.segments' AND step.deleted IS NULL AND campaign.isPublished = true AND campaign.deleted IS NULL",
            Event::class
        ))->getArrayResult();
        foreach ($conditions as $condition) {
            if ([] !== array_intersect($segmentIds, (array) ($condition['properties']['segments'] ?? []))) {
                return $this->itemText('campaign', 'campaign:campaigns', $condition);
            }
        }

        return null;
    }

    /**
     * Returns a text for a published email or campaign, with its name only when the user may see it.
     *
     * @param string               $type the type, such as "email"
     * @param string               $base its permission, such as "email:emails"
     * @param array<string, mixed> $item its name and createdBy
     *
     * @return string the text, such as: the published email "Newsletter"
     */
    private function itemText(string $type, string $base, array $item): string
    {
        return $this->auth->canView($base, (int) $item['createdBy']) ? sprintf('the published %s "%s"', $type, $item['name']) : 'a published '.$type;
    }

    /**
     * What joining these segments sets in motion: running campaigns that use
     * them (Mautic's scheduler adds new members) and published segment
     * emails that reach new members (they have not started yet, or have
     * "Continue sending" on).
     *
     * @param list<LeadList> $segments
     *
     * @return array<string, mixed>
     */
    public function forSegments(array $segments): array
    {
        return $this->forSegmentIds(array_map(fn (LeadList $s): int => (int) $s->getId(), $segments));
    }

    /**
     * @param list<int> $ids
     *
     * @return array<string, mixed>
     */
    public function forSegmentIds(array $ids): array
    {
        $prefix = defined('MAUTIC_TABLE_PREFIX') ? (string) MAUTIC_TABLE_PREFIX : '';
        $campaigns = $this->connection->fetchAllAssociative(
            "SELECT DISTINCT c.id, c.name FROM {$prefix}campaigns c JOIN {$prefix}campaign_leadlist_xref x ON x.campaign_id = c.id
             WHERE x.leadlist_id IN (?) AND c.is_published = 1 AND c.deleted IS NULL ORDER BY c.id",
            [$ids], [ArrayParameterType::INTEGER]
        );
        $now    = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $emails = $this->connection->fetchAllAssociative(
            "SELECT DISTINCT e.id, e.name, e.subject FROM {$prefix}emails e JOIN {$prefix}email_list_xref x ON x.email_id = e.id
             WHERE x.leadlist_id IN (?) AND e.is_published = 1 AND e.email_type = 'list'
               AND (e.publish_down IS NULL OR e.publish_down > ?)
               AND (e.publish_up > ? OR (e.publish_up IS NOT NULL AND e.continue_sending = 1)) ORDER BY e.id",
            [$ids, $now, $now], [ArrayParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING]
        );
        $cast = fn (array $rows): array => array_map(fn (array $r): array => ['id' => (int) $r['id']] + $r, $rows);

        return [
            'running_campaigns'        => $cast($campaigns),
            'published_segment_emails' => $cast($emails),
            'note'                     => [] === $campaigns && [] === $emails
                ? 'New members enter no running campaign and get no published segment email.'
                : 'New members enter these campaigns with the next campaign run and get these segment emails with the next broadcast run (cron) after their start date, unless they are Do-Not-Contact.',
        ];
    }
}
