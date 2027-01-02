<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The number of people publish_email shows while Mautic's segment job still has to fill a new or changed segment.
 */
final class SegmentCountTest extends FunctionalTestCase
{
    private const START       = '2030-01-01T09:00:00+01:00';
    private const START_ERROR = 'The email cannot start now: Mautic has not filled the segment "%s" since its last change.';

    /** Creates one contact in Kiel and two in Hamburg. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        foreach (['Kiel', 'Hamburg', 'Hamburg'] as $i => $city) {
            self::createContact(['email' => sprintf('count%d@example.com', $i), 'city' => $city]);
        }
    }

    /** The form shows how many people match a new segment, and the exact number once Mautic has filled it. */
    public function testFormOfNewSegment(): void
    {
        $segmentId = self::createCitySegment('New', 'Hamburg');
        $emailId   = self::createSegmentEmail('For a new segment', $segmentId);

        $messageBefore = self::formMessage($emailId);
        self::fillSegment($segmentId);

        self::assertStringContainsString(
            'Publishing SENDS this email to the contacts of its segments, except Do-Not-Contact and contacts who switched its topic off. People who join its segments after the start do not get it. The numbers are estimates: about 2 contact(s) in "New". Mautic has not filled all these segments since their last change, and its segment job has to do so before the start. Name: ',
            $messageBefore
        );
        self::assertStringContainsString('Publishing SENDS this email to 2 contact(s), ', self::formMessage($emailId));
    }

    /** After a change of its filters, a segment is counted with the new ones. */
    public function testChangedSegment(): void
    {
        $segmentId = self::createCitySegment('Changed', 'Kiel');
        $emailId   = self::createSegmentEmail('For a changed segment', $segmentId);
        self::fillSegment($segmentId);
        $countBefore = self::effects($emailId)['recipients'];

        $updated = self::mcp(self::CONTACTS_WRITE)->data('update_segment', ['id' => $segmentId, 'filters' => self::cityFilters('Hamburg')]);
        $effects = self::effects($emailId);

        self::assertSame(1, $countBefore);
        self::assertSame(2, $updated['matching_contacts']);
        self::assertNull($effects['recipients']);
        self::assertSame([['id' => $segmentId, 'name' => 'Changed', 'contacts' => 2]], $effects['segments']);
    }

    /** The number stays exact after changes that Mautic's segment job does not act on: a new name, no filters. */
    public function testChangesWithoutSegmentJob(): void
    {
        $segmentId = self::createCitySegment('Old name', 'Kiel');
        $emailId   = self::createSegmentEmail('For a renamed segment', $segmentId);
        self::fillSegment($segmentId);

        self::mcp(self::CONTACTS_WRITE)->data('update_segment', ['id' => $segmentId, 'name' => 'New name']);
        $renamedCount = self::effects($emailId)['recipients'];
        self::mcp(self::CONTACTS_WRITE)->data('update_segment', ['id' => $segmentId, 'filters' => []]);

        self::assertSame([1, 1], [$renamedCount, self::effects($emailId)['recipients']]);
    }

    /** New filters of an unpublished segment in the filters change nothing: the segment job does not fill it. */
    public function testUnpublishedSegmentInFilters(): void
    {
        $baseId  = self::createCitySegment('Switched off', 'Kiel');
        $topId   = self::createDynamicSegment('Uses it', [['field' => 'leadlist', 'operator' => 'in', 'value' => [$baseId]]]);
        $emailId = self::createSegmentEmail('Through an unpublished segment', $topId);
        self::fillSegment($topId);
        self::mcp(self::CONTACTS_WRITE)->data('update_segment', ['id' => $baseId, 'filters' => self::cityFilters('Hamburg')]);
        self::mautic()->execute('UPDATE lead_lists SET is_published = 0 WHERE id = ?', $baseId);

        $recipientCount = self::effects($emailId)['recipients'];
        self::fillSegment($topId);

        self::assertSame([1, 1], [$recipientCount, self::effects($emailId)['recipients']]);
    }

    /** The count has the contacts somebody added by hand, and not the ones somebody removed by hand, like the segment job. */
    public function testContactsAddedAndRemovedByHand(): void
    {
        $segmentId = self::createCitySegment('By hand', 'Bremen');
        $removedId = self::createContact(['email' => 'removed@example.com', 'city' => 'Bremen']);
        self::createContact(['email' => 'matching@example.com', 'city' => 'Bremen']);
        $emailId = self::createSegmentEmail('For a segment changed by hand', $segmentId);
        self::fillSegment($segmentId);
        self::addToSegment($segmentId, self::createContact(['email' => 'added@example.com', 'city' => 'Bremen']));
        self::mautic()->api('POST', sprintf('segments/%d/contact/%d/remove', $segmentId, $removedId));
        self::mcp(self::CONTACTS_WRITE)->data('update_segment', [
            'id'      => $segmentId,
            'filters' => [['field' => 'city', 'operator' => 'startsWith', 'value' => 'Brem']],
        ]);

        $effectsBefore = self::effects($emailId);
        self::fillSegment($segmentId);

        self::assertSame(2, $effectsBefore['segments'][0]['contacts']);
        self::assertSame(2, self::effects($emailId)['recipients']);
    }

    /** The note also counts the filled segments, and a segment the email leaves out. */
    public function testFilledAndExcludedSegments(): void
    {
        $filledId   = self::createSegment('Filled');
        $excludedId = self::createCitySegment('Left out', 'Hamburg');
        $emailId    = self::createSegmentEmail('With an exclusion', $filledId);
        self::addToSegment($filledId, self::createContact(['email' => 'filled@example.com']));
        self::excludeSegment($emailId, $excludedId);

        $effects = self::effects($emailId);

        self::assertSame([['id' => $excludedId, 'name' => 'Left out', 'contacts' => 2]], $effects['excluded_segments']);
        self::assertStringContainsString('The numbers are estimates: about 1 contact(s) in "Filled", without about 2 contact(s) in "Left out". ', $effects['note']);
    }

    /** A filled segment is counted again when a segment in its filters changed. */
    public function testChangedSegmentInFilters(): void
    {
        $baseId  = self::createCitySegment('Base', 'Kiel');
        $topId   = self::createDynamicSegment('Top', [['field' => 'leadlist', 'operator' => 'in', 'value' => [$baseId]]]);
        $emailId = self::createSegmentEmail('Through a segment', $topId);
        self::fillSegment($topId);
        $countBefore = self::effects($emailId)['recipients'];

        self::mcp(self::CONTACTS_WRITE)->data('update_segment', ['id' => $baseId, 'filters' => self::cityFilters('Hamburg')]);

        self::assertSame(1, $countBefore);
        self::assertNull(self::effects($emailId)['recipients']);
    }

    /** When Mautic cannot count a segment, the note says so. */
    public function testSegmentThatCannotBeCounted(): void
    {
        $segmentId = self::createCitySegment('Broken', 'Kiel');
        $emailId   = self::createSegmentEmail('For a broken segment', $segmentId);
        self::mautic()->execute('UPDATE lead_lists SET filters = REPLACE(filters, ?, ?) WHERE id = ?', 's:4:"city"', 's:4:"gone"', $segmentId);

        self::assertStringContainsString('an unknown number of contact(s) in "Broken"', self::effects($emailId)['note']);
    }

    /** An email does not start now while Mautic still has to fill its segment: nobody would get it. */
    public function testStartNowIsRejectedForNewSegment(): void
    {
        $segmentId = self::createCitySegment('Empty', 'Hamburg');
        $emailId   = self::createSegmentEmail('Starts now', $segmentId);

        $error = self::mcp(self::EMAILS_LIVE)->error('publish_email', ['id' => $emailId, 'dryRun' => true]);
        self::fillSegment($segmentId);

        self::assertStringStartsWith(sprintf(self::START_ERROR, 'Empty'), $error);
        self::assertSame(2, self::mcp(self::EMAILS_LIVE)->data('publish_email', ['id' => $emailId, 'dryRun' => true])['live_effects']['recipients']);
    }

    /** An email does not start now while Mautic still has to fill a segment it leaves out: its contacts would get it. */
    public function testStartNowIsRejectedForNewExcludedSegment(): void
    {
        $emailId = self::createSegmentEmail('Starts now with an exclusion', self::createSegment('Included'));
        self::excludeSegment($emailId, self::createCitySegment('Empty exclusion', 'Hamburg'));

        $error = self::mcp(self::EMAILS_LIVE)->error('publish_email', ['id' => $emailId]);

        self::assertStringStartsWith(sprintf(self::START_ERROR, 'Empty exclusion'), $error);
    }

    /**
     * An email does not start now when its segment gets other filters while the form is open.
     *
     * @param list<array<string, string>> $filters the filters of the segment before
     */
    #[DataProvider('filtersBefore')]
    public function testFiltersChangedWhileFormIsOpen(array $filters): void
    {
        $segmentId = self::createDynamicSegment('Changed meanwhile', $filters);
        $emailId   = self::createSegmentEmail('Starts now with a form', $segmentId);
        self::fillSegment($segmentId);

        $error = self::mcpWithForms()->callWithOpenForm('publish_email', ['id' => $emailId], static function () use ($segmentId): array {
            self::mcp(self::CONTACTS_WRITE)->data('update_segment', ['id' => $segmentId, 'filters' => self::cityFilters('Hamburg')]);

            return ['result' => self::CONFIRMATION];
        })->error();

        self::assertStringStartsWith(sprintf(self::START_ERROR, 'Changed meanwhile'), $error);
        self::assertFalse(self::email($emailId)['isPublished']);
    }

    /** An email does not start now when a segment in the filters of its segment gets filters while the form is open. */
    public function testSegmentInFiltersChangedWhileFormIsOpen(): void
    {
        $baseId  = self::createDynamicSegment('Without filters', []);
        $topId   = self::createDynamicSegment('Uses it meanwhile', [['field' => 'leadlist', 'operator' => 'in', 'value' => [$baseId]]]);
        $emailId = self::createSegmentEmail('Starts now through another segment', $topId);
        self::fillSegment($topId);

        $error = self::mcpWithForms()->callWithOpenForm('publish_email', ['id' => $emailId], static function () use ($baseId): array {
            self::mcp(self::CONTACTS_WRITE)->data('update_segment', ['id' => $baseId, 'filters' => self::cityFilters('Hamburg')]);

            return ['result' => self::CONFIRMATION];
        })->error();

        self::assertStringStartsWith(sprintf(self::START_ERROR, 'Uses it meanwhile'), $error);
        self::assertFalse(self::email($emailId)['isPublished']);
    }

    /**
     * Returns the filters a segment has when the form opens.
     *
     * @return array<string, array{list<array<string, string>>}> the filters
     */
    public static function filtersBefore(): array
    {
        return ['other filters' => [self::cityFilters('Kiel')], 'no filters' => [[]]];
    }

    /**
     * Creates a segment with the contacts of a city.
     *
     * @param string $name its name
     * @param string $city the city
     *
     * @return int its ID
     */
    private static function createCitySegment(string $name, string $city): int
    {
        return self::createDynamicSegment($name, self::cityFilters($city));
    }

    /**
     * Returns filters for the contacts of a city.
     *
     * @param string $city the city
     *
     * @return list<array<string, string>> the filters
     */
    private static function cityFilters(string $city): array
    {
        return [['field' => 'city', 'operator' => '=', 'value' => $city]];
    }

    /**
     * Runs Mautic's segment job for a segment, in a later second than its last change: the dates have no fractions, and
     * a change in the second of the fill counts as new.
     *
     * @param int $segmentId the segment
     */
    private static function fillSegment(int $segmentId): void
    {
        sleep(1);
        self::mautic()->console('mautic:segments:update', '-i', (string) $segmentId);
    }

    /**
     * Returns the live effects a dry run of publishing an email shows.
     *
     * @param int $emailId the email
     *
     * @return array<string, mixed> the live_effects
     */
    private static function effects(int $emailId): array
    {
        return self::mcp(self::EMAILS_LIVE)->data('publish_email', ['id' => $emailId, 'publishUp' => self::START, 'dryRun' => true])['live_effects'];
    }

    /**
     * Returns the text of the form that publishing an email shows.
     *
     * @param int $emailId the email
     *
     * @return string the text
     */
    private static function formMessage(int $emailId): string
    {
        $forms = self::mcp(self::EMAILS_LIVE)->callWithForms('publish_email', ['id' => $emailId, 'publishUp' => self::START])->forms();

        return reset($forms)['message'];
    }
}
