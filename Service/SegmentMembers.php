<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Model\AuditLogModel;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Model\ListModel;
use Mautic\LeadBundle\Segment\ContactSegmentService;

/**
 * The contacts of a segment. Mautic fills a segment with filters in its segment job (cron): until the job has run, a new
 * segment is empty and a changed one has its old contacts.
 */
class SegmentMembers
{
    /** How many changes of a segment since its last fill are checked, newest first. */
    private const MAX_CHANGES = 100;

    public function __construct(
        private readonly ListModel $segments,
        private readonly ContactSegmentService $segmentService,
        private readonly AuditLogModel $auditLog,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Returns true when a segment is published, so Mautic updates its contacts. Reads it from the database again, because
     * it can change while a form is open.
     *
     * @param LeadList $segment the segment
     */
    public function isPublished(LeadList $segment): bool
    {
        $this->em->refresh($segment);

        return (bool) $segment->isPublished();
    }

    /**
     * Returns true when Mautic has filled a segment, and the segments its filters use, since their last change. Reads them
     * from the database again, because they can change while a form is open.
     *
     * @param LeadList $segment the segment
     */
    public function isFilled(LeadList $segment): bool
    {
        $uncheckedSegments = [$segment];
        $checkedIds        = [];
        while (null !== $current = array_pop($uncheckedSegments)) {
            $this->em->refresh($current);
            if ($current->needsRebuild() || $this->hasNewFilters($current, min($segment->getLastBuiltDate(), $current->getLastBuiltDate()))) {
                return false;
            }
            $checkedIds[] = (int) $current->getId();
            foreach (array_diff(self::filterSegmentIds($current->getFilters()), $checkedIds) as $usedId) {
                $usedSegment = $this->segments->getEntity($usedId);
                if ($usedSegment instanceof LeadList) {
                    $uncheckedSegments[] = $usedSegment;
                }
            }
        }

        return true;
    }

    /**
     * Counts the contacts of a segment: the ones who match it now when Mautic still has to fill it, else its members.
     *
     * @param LeadList $segment the segment
     *
     * @return int|null the number of contacts, or null when Mautic cannot count them
     */
    public function contactCount(LeadList $segment): ?int
    {
        if (!$this->isFilled($segment)) {
            return $this->matchingContactCount($segment);
        }
        $counts = (array) $this->segments->getRepository()->getLeadCount([(int) $segment->getId()]);

        return (int) reset($counts);
    }

    /**
     * Counts the contacts a saved segment with filters would have if Mautic filled it now: the ones who match its
     * filters, with the contacts somebody added by hand and without the ones somebody removed by hand.
     *
     * ContactSegmentService::getTotalLeadListLeadsCount() also counts the old contacts of a changed segment.
     *
     * @param LeadList $segment the segment
     *
     * @return int|null the number of contacts, or null when Mautic cannot count them
     */
    public function matchingContactCount(LeadList $segment): ?int
    {
        $membersTable = (defined('MAUTIC_TABLE_PREFIX') ? (string) MAUTIC_TABLE_PREFIX : '').'lead_lists_leads';
        $segmentId    = (int) $segment->getId();
        try {
            $matchingContacts = $this->segmentService->getNewLeadListLeadsQueryBuilder($segment, [], false);
            $matchingCount    = $this->em->getConnection()->fetchOne(
                sprintf(
                    'SELECT COUNT(*) FROM (%s) matching WHERE NOT EXISTS (SELECT 1 FROM %s members WHERE members.leadlist_id = %d AND members.lead_id = matching.id AND (members.manually_added = 1 OR members.manually_removed = 1))',
                    $matchingContacts->getSQL(),
                    $membersTable,
                    $segmentId
                ),
                $matchingContacts->getParameters(),
                $matchingContacts->getParameterTypes()
            );
            $addedByHandCount = $this->em->getConnection()->fetchOne(
                sprintf('SELECT COUNT(*) FROM %s WHERE leadlist_id = ? AND manually_added = 1 AND manually_removed = 0', $membersTable),
                [$segmentId]
            );

            return (int) $matchingCount + (int) $addedByHandCount;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Returns true when the filters of a segment changed after a date. LeadList::needsRebuild() misses these changes,
     * because Mautic sets the modified date of a segment only once.
     *
     * @param LeadList                $segment the segment
     * @param \DateTimeInterface|null $since   the date, or null when Mautic never filled the segment
     */
    private function hasNewFilters(LeadList $segment, ?\DateTimeInterface $since): bool
    {
        if (null === $since || [] === $segment->getFilters() || !$segment->isPublished()) {
            return false;
        }
        foreach ($this->auditLog->getLogForObject('segment', $segment->getId(), $since, self::MAX_CHANGES, 'lead') as $change) {
            if ('update' === $change['action'] && isset($change['details']['filters'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the segments that the filters of a segment or of dynamic content use.
     *
     * @param array<mixed> $filters the filters
     *
     * @return list<int> the IDs
     */
    public static function filterSegmentIds(array $filters): array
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
}
