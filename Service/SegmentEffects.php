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
        $segmentIds   = $this->dependentSegmentIds((int) $segment->getId());
        $emailName    = $this->publishedEmailName($segmentIds);
        $campaignName = $this->publishedCampaignName($segmentIds);
        if (null === $emailName && null === $campaignName) {
            return;
        }

        throw new ToolCallException(sprintf(
            'Nothing was changed: the published %s "%s" uses this segment, directly or through another segment. Offer the user a new segment instead (create_segment). On this Mautic instance, only a person can change this one, in Mautic: %s/s/segments/view/%d',
            null !== $emailName ? 'email' : 'campaign',
            $emailName ?? $campaignName,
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
            foreach ($row['filters'] as $filter) {
                if ('leadlist' !== ($filter['field'] ?? null)) {
                    continue;
                }
                // Old filters have their value outside of "properties".
                foreach ((array) ($filter['properties']['filter'] ?? $filter['filter'] ?? []) as $usedId) {
                    $dependentIds[(int) $usedId][] = (int) $row['id'];
                }
            }
        }

        $segmentIds = [$segmentId];
        for ($i = 0; $i < count($segmentIds); ++$i) {
            $segmentIds = array_values(array_unique([...$segmentIds, ...$dependentIds[$segmentIds[$i]] ?? []]));
        }

        return $segmentIds;
    }

    /**
     * Returns the name of the newest published email that goes to one of these segments or leaves one out.
     *
     * @param list<int> $segmentIds the segments
     *
     * @return string|null the name, or null when there is no such email
     */
    private function publishedEmailName(array $segmentIds): ?string
    {
        $rows = $this->em->createQuery(sprintf(
            'SELECT DISTINCT email.id, email.name FROM %s email LEFT JOIN email.lists included LEFT JOIN email.excludedLists excluded
             WHERE email.isPublished = true AND (included.id IN (:segmentIds) OR excluded.id IN (:segmentIds)) ORDER BY email.id DESC',
            Email::class
        ))->setParameter('segmentIds', $segmentIds)->setMaxResults(1)->getArrayResult();

        return $rows[0]['name'] ?? null;
    }

    /**
     * Returns the name of a published campaign that takes its contacts from one of these segments, or has a step that
     * checks if a contact is in one.
     *
     * @param list<int> $segmentIds the segments
     *
     * @return string|null the name, or null when there is no such campaign
     */
    private function publishedCampaignName(array $segmentIds): ?string
    {
        $campaigns = $this->em->createQuery(sprintf(
            'SELECT DISTINCT campaign.id, campaign.name FROM %s campaign JOIN campaign.lists source
             WHERE campaign.isPublished = true AND campaign.deleted IS NULL AND source.id IN (:segmentIds) ORDER BY campaign.id DESC',
            Campaign::class
        ))->setParameter('segmentIds', $segmentIds)->setMaxResults(1)->getArrayResult();
        if ([] !== $campaigns) {
            return $campaigns[0]['name'];
        }

        $conditions = $this->em->createQuery(sprintf(
            "SELECT campaign.name, step.properties FROM %s step JOIN step.campaign campaign
             WHERE step.type = 'lead.segments' AND step.deleted IS NULL AND campaign.isPublished = true AND campaign.deleted IS NULL",
            Event::class
        ))->getArrayResult();
        foreach ($conditions as $condition) {
            if ([] !== array_intersect($segmentIds, (array) ($condition['properties']['segments'] ?? []))) {
                return $condition['name'];
            }
        }

        return null;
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
