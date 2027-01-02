<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tools;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\LeadList;
use Mcp\Exception\ToolCallException;
use Mcp\Server\RequestContext;
use MauticPlugin\KopexaMcpBundle\Service\ConfirmationForm;
use MauticPlugin\KopexaMcpBundle\Service\ContactPrivacy;
use MauticPlugin\KopexaMcpBundle\Service\EmailTopics;
use MauticPlugin\KopexaMcpBundle\Service\EmailLiveEffects;
use MauticPlugin\KopexaMcpBundle\Service\McpUserContext;
use MauticPlugin\KopexaMcpBundle\Service\SegmentMembers;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Publishing, unpublishing and deleting emails: the steps after a draft.
 * Each has its own opt-in scope (mcp:emails:publish, mcp:emails:delete)
 * and Mautic's publish/delete permission, and reports its effects first
 * with dryRun. Publishing also asks the user in a form.
 *
 * - Publishing a SEGMENT email sends it: Mautic's broadcast job (cron)
 *   mails every member of its segments who has not received it.
 * - Publishing a TEMPLATE email makes it usable; it is sent when a running
 *   campaign step or a form action uses it.
 * - Only unpublished emails can be deleted, and none that a campaign uses
 *   (the campaign step would break). Deleting removes its statistics.
 */
class EmailLifecycleTools
{
    private const OUTDATED_FORM = 'Nothing was published: the email, its start or its campaigns changed after the form was shown. Call publish_email again to show the user the new form.';

    public function __construct(
        private readonly McpUserContext $auth,
        private readonly EmailModel $emails,
        private readonly EmailTopics $topics,
        private readonly EmailLiveEffects $liveEffects,
        private readonly SegmentMembers $segmentMembers,
        private readonly ConfirmationForm $form,
        private readonly CoreParametersHelper $parameters,
        private readonly ValidatorInterface $validator,
        private readonly ContactPrivacy $privacy,
    ) {
    }

    /**
     * Publish an email (publish: true) or take it back (publish: false). Publishing a SEGMENT email SENDS it: Mautic's broadcast job mails all members of its segments who did not get it yet. People who join after the start date get it only if the email has "Continue sending" on. A template email is sent by the running campaigns and forms that use it. Before it publishes, this tool asks the user in a form with the start, the recipients and the campaigns. Only the user answers it. If the app shows no form, nothing is published: give the user the "url" to publish it in Mautic. dryRun returns live_effects without a form. Needs the scope mcp:emails:publish.
     *
     * @param string|null $publishUp Segment emails: start sending at this time, not in the past (ISO 8601, e.g. 2026-12-01T09:00:00+01:00). Without an offset, it is in the time zone of the user. Without publishUp, the email keeps its start date, or starts with the next broadcast run if it has none
     *
     * @return array<string, mixed>
     */
    public function publishEmail(RequestContext $context, int $id, bool $publish = true, ?string $publishUp = null, bool $dryRun = false): array
    {
        $email = $this->email($id);
        $this->auth->requireEntityAccess($context, $email, 'email:emails', 'publish');

        $requestedStart = null;
        if (null !== $publishUp && '' !== trim($publishUp)) {
            if (!$publish) {
                throw new ToolCallException('publishUp only applies when publishing.');
            }
            try {
                $requestedStart = new \DateTime($publishUp, $this->timeZone($context));
            } catch (\Exception) {
                throw new ToolCallException(sprintf('publishUp "%s" is not a date and time (ISO 8601).', $publishUp));
            }
        }
        $start = null;
        if ($publish) {
            $this->requireLaterStart($email, $requestedStart);
            $this->requireMarketingRules($email);
            $start = $requestedStart ?? $this->defaultStart($email);
        }

        $campaigns = $this->campaignsUsing($email);
        $result    = [
            'id'           => $email->getId(),
            'name'         => $email->getName(),
            'type'         => 'list' === $email->getEmailType() ? 'segment' : 'template',
            'published'    => (bool) $email->getIsPublished(),
            'live_effects' => $this->effects($context, $email, $campaigns, $publish, $start),
            'url'          => $this->url($email),
        ] + $this->topics->describe($email);

        if ($publish === (bool) $email->getIsPublished() && null === $start) {
            return ['message' => $publish ? 'Already published.' : 'Already unpublished.'] + $result;
        }
        if ($publish) {
            $this->requirePublishable($email, $start ?? $email->getPublishUp());
        }
        if ($dryRun) {
            return ['dry_run' => true, 'message' => 'Dry run, nothing changed.'] + $result;
        }
        if ($publish) {
            if (!$this->form->isSupported($context)) {
                return ['message' => 'Nothing was published: this app cannot show the form that asks the user. The user can publish the email in Mautic, at "url".'] + $result;
            }
            $formName = $this->formName($email, $email->getRevision(), $start, $campaigns);
            if ($this->form->isOutdated($context, $formName)) {
                throw new ToolCallException(self::OUTDATED_FORM);
            }
            if (!$this->form->isConfirmed($context, $formName, $this->formMessage($context, $email, $start, $result['live_effects']), 'Publish this email')) {
                return ['message' => 'Nothing was published: the user did not tick the box and send the form. Ask the user before you try again. The user can also publish the email in Mautic, at "url".'] + $result;
            }
            $this->requireLaterStart($email, $requestedStart);
            if ($formName !== $this->formName($email, $this->savedRevision($id), $start, $this->campaignsUsing($email))) {
                throw new ToolCallException(self::OUTDATED_FORM);
            }
            $this->requirePublishable($email, $start ?? $email->getPublishUp());
        }

        $email->setIsPublished($publish);
        if (null !== $start) {
            $email->setPublishUp($start);
        }
        $this->emails->saveEntity($email);
        $this->auth->audit('email', (int) $email->getId(), $publish ? 'publish' : 'unpublish', null !== $start ? ['publishUp' => $start->format(DATE_ATOM)] : []);

        return ['message' => $publish ? 'Published.' : 'Unpublished: no further sends.', 'published' => $publish] + $result;
    }

    /**
     * Delete an email. Only unpublished emails that no campaign uses can be deleted (unpublish first with publish_email). Its statistics are deleted with it. Call with dryRun first and show the user what is lost. Needs the scope mcp:emails:delete.
     *
     * @return array<string, mixed>
     */
    public function deleteEmail(RequestContext $context, int $id, bool $dryRun = false): array
    {
        $email = $this->email($id);
        $this->auth->requireEntityAccess($context, $email, 'email:emails', 'delete');
        if ((bool) $email->getIsPublished()) {
            // Also when it is only scheduled (publishUp in the future): it will send.
            throw new ToolCallException('The email is published. Unpublish it first (publish_email with publish: false).');
        }
        $campaigns = $this->campaignsUsing($email);
        if ([] !== $campaigns) {
            throw new ToolCallException('Campaigns use this email; deleting it would break their steps: '.implode(', ', array_map(fn (array $c): string => sprintf('"%s" (%d)', $c['name'], $c['id']), $campaigns)).'. Remove the steps first.');
        }

        $result = [
            'id'    => $email->getId(),
            'name'  => $email->getName(),
            'lost'  => ['sent' => (int) $email->getSentCount(true), 'read' => (int) $email->getReadCount(true), 'note' => 'Statistics of this email are deleted with it.'],
        ];
        if ($dryRun) {
            return ['dry_run' => true, 'message' => 'Dry run, nothing deleted.'] + $result;
        }
        $this->emails->deleteEntity($email);
        $this->auth->audit('email', $id, 'delete', ['name' => $result['name']]);

        return ['message' => 'Deleted.'] + $result;
    }

    private function email(int $id): Email
    {
        $email = $this->emails->getEntity($id);
        if (!$email instanceof Email || !$email->getId()) {
            throw new ToolCallException(sprintf('Email %d not found.', $id));
        }

        return $email;
    }

    /** Now, for a segment email without a start date: Mautic's broadcast job skips those. */
    private function defaultStart(Email $email): ?\DateTime
    {
        return 'list' === $email->getEmailType() && null === $email->getPublishUp() ? new \DateTime() : null;
    }

    /**
     * Rejects a start date in the past. With the parameter kopexa_mcp_publish_notice_minutes, a segment email also has to
     * start at least that many minutes later, so there is time to take it back. Checked before the form is shown and again
     * after the answer, because time passes in between.
     *
     * @param Email                   $email          the email
     * @param \DateTimeInterface|null $requestedStart the date asked for, or null to keep the date of the email
     *
     * @throws ToolCallException when the email would start too early
     */
    private function requireLaterStart(Email $email, ?\DateTimeInterface $requestedStart): void
    {
        $now = new \DateTimeImmutable();
        if (null !== $requestedStart && $requestedStart < $now) {
            throw new ToolCallException(sprintf('publishUp "%s" is in the past. Without publishUp, the email keeps its start date, or starts with the next broadcast run if it has none.', $requestedStart->format(DATE_ATOM)));
        }
        $noticeMinutes = (int) $this->parameters->get('kopexa_mcp_publish_notice_minutes', 0);
        $startDate     = $requestedStart ?? $email->getPublishUp() ?? $now;
        if ($noticeMinutes > 0 && 'list' === $email->getEmailType() && $startDate < $now->modify(sprintf('+%d minutes', $noticeMinutes))) {
            throw new ToolCallException(sprintf('On this Mautic instance, a segment email starts at least %d minutes after it is published. Set publishUp a few minutes later than that: the user also needs time to answer the form.', $noticeMinutes));
        }
    }

    /**
     * Rejects a segment email without a segment or an unsubscribe link, or one that also goes to people who unsubscribed.
     * Service emails (template) may do without.
     *
     * @param Email $email the email
     *
     * @throws ToolCallException when a person has to change the email first
     */
    private function requireMarketingRules(Email $email): void
    {
        if ('list' !== $email->getEmailType()) {
            return;
        }
        if ($email->getLists()->isEmpty()) {
            throw new ToolCallException('The segment email has no segment. Add one before publishing.');
        }
        if (!str_contains((string) $email->getCustomHtml(), '{unsubscribe_url}') && !str_contains((string) $email->getCustomHtml(), '{unsubscribe_text}')) {
            throw new ToolCallException('The segment email has no unsubscribe link ({unsubscribe_url}). Add one before publishing.');
        }
        if ($email->getSendToDnc()) {
            throw new ToolCallException('The segment email also goes to people who unsubscribed ("Send to unsubscribed contacts" is on). Only a person can publish it, in Mautic.');
        }
    }

    /**
     * Rejects an email that cannot be published as it is now. Checked before the form is shown and again after the
     * answer, because its segments, and which of them the user may use, can change in between.
     *
     * @param Email                   $email     the email
     * @param \DateTimeInterface|null $startDate its start date once it is published
     *
     * @throws ToolCallException when the email, its segments or its start have to change first
     */
    private function requirePublishable(Email $email, ?\DateTimeInterface $startDate): void
    {
        $this->requirePublishedSegments($email);
        $this->requireValidEmail($email, $startDate);
        $this->requireFilledSegments($email, $startDate);
    }

    /**
     * Rejects a segment email when one of its segments, or one it leaves out, is unpublished: Mautic does not update the
     * contacts of such a segment.
     *
     * @param Email $email the email
     *
     * @throws ToolCallException when the email needs another segment, or a person has to publish this one
     */
    private function requirePublishedSegments(Email $email): void
    {
        if ('list' !== $email->getEmailType()) {
            return;
        }
        foreach ([...$email->getLists(), ...$email->getExcludedLists()] as $segment) {
            if (!$this->segmentMembers->isPublished($segment)) {
                throw new ToolCallException(sprintf('The segment "%s" of the email is not published, so Mautic does not update its contacts. Use another segment, or ask the user to publish it in Mautic.', $segment->getName()));
            }
        }
    }

    /**
     * Rejects an email that Mautic's own email page would not save, for example one with a link without https://. Mautic
     * checks this only in its page and its API, not when the model saves the email. Its messages do not say which address
     * field is wrong, so the name of the field is added.
     *
     * @param Email                   $email     the email
     * @param \DateTimeInterface|null $startDate its start date once it is published
     *
     * @throws ToolCallException when the email has to be corrected first
     */
    private function requireValidEmail(Email $email, ?\DateTimeInterface $startDate): void
    {
        $savedStart = $email->getPublishUp();
        $email->setPublishUp($startDate);
        $violations = $this->validator->validate($email);
        $email->setPublishUp($savedStart);

        $messages = [];
        foreach ($violations as $violation) {
            $field      = $violation->getPropertyPath();
            $messages[] = '- '.(str_ends_with($field, 'Address') ? $field.': ' : '').$violation->getMessage();
        }
        if ([] !== $messages) {
            throw new ToolCallException("Mautic does not accept this email. Correct it first, with update_email or in Mautic:\n".implode("\n", array_unique($messages)));
        }
    }

    /**
     * Rejects a segment email that starts now while Mautic still has to fill one of its segments. People who join after
     * the start do not get the email, and the ones in a segment it leaves out would get it.
     *
     * @param Email                   $email     the email
     * @param \DateTimeInterface|null $startDate its start date once it is published
     *
     * @throws ToolCallException when the email would go out before its segments are filled
     */
    private function requireFilledSegments(Email $email, ?\DateTimeInterface $startDate): void
    {
        if ('list' !== $email->getEmailType() || $startDate > new \DateTime()) {
            return;
        }
        $segment = $this->unfilledSegment($email);
        if (null !== $segment) {
            throw new ToolCallException(sprintf('The email cannot start now: Mautic has not filled the segment "%s" since its last change. Set publishUp to a time after the next run of its segment job (cron).', $segment->getName()));
        }
    }

    /**
     * Returns the name of the form. It is another one when the email, its start or the published campaigns that send it
     * change, so an answer counts only for what the user saw. The number of people is not part of it: a segment can grow
     * until the start.
     *
     * @param Email                                               $email     the email
     * @param int|null                                            $revision  its revision, or null when it was deleted
     * @param \DateTime|null                                      $start     the new start date, or null to keep the date of the email
     * @param list<array{id: int, name: string, published: bool}> $campaigns the campaigns with a step sending it
     *
     * @return string the name
     */
    private function formName(Email $email, ?int $revision, ?\DateTime $start, array $campaigns): string
    {
        $startDate          = $start ?? $email->getPublishUp();
        $publishedCampaigns = array_filter($campaigns, fn (array $campaign): bool => $campaign['published']);
        $nameParts          = [$revision, $startDate > new \DateTime() ? $startDate->getTimestamp() : 'now', array_column($publishedCampaigns, 'name', 'id')];

        return sprintf('publish_%d_%s', $email->getId(), hash('xxh128', serialize($nameParts)));
    }

    /**
     * Returns what the user confirms, on one line because clients show it as plain text. The names come last, so a client
     * that cuts a long text still shows the start and the number of people.
     *
     * @param RequestContext       $context the request
     * @param Email                $email   the email
     * @param \DateTime|null       $start   the new start date, or null to keep the date of the email
     * @param array<string, mixed> $effects the live_effects of publishing it
     *
     * @return string the text of the form
     */
    private function formMessage(RequestContext $context, Email $email, ?\DateTime $start, array $effects): string
    {
        $isSegmentEmail = 'list' === $email->getEmailType();
        $startDate      = $start ?? $email->getPublishUp();
        $timeZone       = $this->timeZone($context);
        $startText      = match (true) {
            $startDate > new \DateTime() => sprintf('%s (%s)', (clone $startDate)->setTimezone($timeZone)->format('l j F Y, H:i'), $timeZone->getName()),
            $isSegmentEmail              => 'now, with the next broadcast run',
            default                      => 'now',
        };
        $names = $isSegmentEmail ? $effects['segments'] : array_filter($effects['campaigns'], fn (array $campaign): bool => $campaign['published']);
        $parts = [
            'Publish this email?',
            sprintf('Start: %s.', $startText),
            $effects['note'],
            sprintf('Name: "%s".', $email->getName()),
            sprintf('Subject: "%s".', $email->getSubject()),
        ];
        if ([] !== $names) {
            $parts[] = sprintf('%s: "%s".', $isSegmentEmail ? 'Segments' : 'Published campaigns', implode('", "', array_column($names, 'name')));
        }

        return implode(' ', $parts);
    }

    /**
     * Returns the time zone of the user, or the one of this Mautic when the user has none.
     *
     * @param RequestContext $context the request
     *
     * @return \DateTimeZone the time zone
     */
    private function timeZone(RequestContext $context): \DateTimeZone
    {
        return new \DateTimeZone($this->auth->user($context)->getTimezone() ?: $this->parameters->getDefaultTimezone());
    }

    /**
     * Reads the revision of an email from the database. Every save in Mautic raises it, also one made while a form was open.
     *
     * @param int $id the email
     *
     * @return int|null the revision, or null when the email was deleted
     */
    private function savedRevision(int $id): ?int
    {
        $row = $this->emails->getRepository()->createQueryBuilder('email')
            ->select('email.revision')
            ->where('email.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();

        return $row['revision'] ?? null;
    }

    /**
     * Returns what publishing an email does, or what taking it back does.
     *
     * @param RequestContext                                      $context   the request
     * @param Email                                               $email     the email
     * @param list<array{id: int, name: string, published: bool}> $campaigns the campaigns with a step sending it
     * @param bool                                                $publish   true to publish it, false to take it back
     * @param \DateTime|null                                      $start     the new start date, or null to keep the date of the email
     *
     * @return array<string, mixed> the live_effects
     */
    private function effects(RequestContext $context, Email $email, array $campaigns, bool $publish, ?\DateTime $start): array
    {
        if (!$publish) {
            return [
                'campaigns' => $campaigns,
                'note'      => 'list' === $email->getEmailType()
                    ? 'Mautic stops sending it to segment members who have not received it yet.'
                    : 'Campaign steps and forms that use it can no longer send it.',
            ];
        }
        if ('list' === $email->getEmailType()) {
            $startDate      = $start ?? $email->getPublishUp();
            $newMembersNote = $email->getContinueSending() ? ', and later to new segment members.' : '. People who join its segments after the start do not get it.';
            $when           = $startDate > new \DateTime() ? $startDate->format(DATE_ATOM) : 'with the next broadcast run (cron)';
            if (null !== $this->unfilledSegment($email)) {
                $segments         = $this->segmentsWithContactCount($context, $email->getLists());
                $excludedSegments = $this->segmentsWithContactCount($context, $email->getExcludedLists());

                return [
                    'sends'             => true,
                    'recipients'        => null,
                    'segments'          => $segments,
                    'excluded_segments' => $excludedSegments,
                    'when'              => $when,
                    'note'              => sprintf(
                        'Publishing SENDS this email to the contacts of its segments, except Do-Not-Contact and contacts who switched its topic off%s The numbers are estimates: %s%s. Mautic has not filled all these segments since their last change, and its segment job has to do so before the start.',
                        $newMembersNote,
                        $this->contactCountText($segments),
                        [] !== $excludedSegments ? ', without '.$this->contactCountText($excludedSegments) : ''
                    ),
                ];
            }
            $recipientCount = $this->privacy->visibleCount($context, $this->recipientCount($email, $startDate));

            return [
                'sends'      => true,
                'recipients' => $recipientCount,
                'segments'   => array_map(fn ($s): array => ['id' => (int) $s->getId(), 'name' => (string) $s->getName()], $email->getLists()->toArray()),
                'when'       => $when,
                'note'       => sprintf('Publishing SENDS this email to %s contact(s), except Do-Not-Contact and contacts who switched its topic off%s', $recipientCount, $newMembersNote),
            ];
        }

        return [
            'sends'     => [] !== array_filter($campaigns, fn (array $c): bool => $c['published']),
            'campaigns' => $campaigns,
            'note'      => [] === $campaigns
                ? 'Not used by any campaign: publishing alone sends nothing.'
                : 'Published campaigns that use it send it to contacts reaching that step.',
        ];
    }

    /**
     * Returns a segment of the email, or one it leaves out, that Mautic has not filled since its last change.
     *
     * @param Email $email the segment email
     *
     * @return LeadList|null the segment, or null when all of them are filled
     */
    private function unfilledSegment(Email $email): ?LeadList
    {
        foreach ([...$email->getLists(), ...$email->getExcludedLists()] as $segment) {
            if (!$this->segmentMembers->isFilled($segment)) {
                return $segment;
            }
        }

        return null;
    }

    /**
     * Returns segments with the number of their contacts, also for segments that Mautic still has to fill.
     *
     * @param RequestContext     $context  the request
     * @param iterable<LeadList> $segments the segments
     *
     * @return list<array{id: int, name: string, contacts: int|string|null}> null when Mautic cannot count the contacts, a text when the user may not see the number
     */
    private function segmentsWithContactCount(RequestContext $context, iterable $segments): array
    {
        $segmentsWithCount = [];
        foreach ($segments as $segment) {
            $segmentsWithCount[] = ['id' => (int) $segment->getId(), 'name' => (string) $segment->getName(), 'contacts' => $this->privacy->visibleCount($context, $this->segmentMembers->contactCount($segment))];
        }

        return $segmentsWithCount;
    }

    /**
     * Returns the number of contacts of each segment as text for the user.
     *
     * @param list<array{id: int, name: string, contacts: int|string|null}> $segments the segments
     *
     * @return string the text
     */
    private function contactCountText(array $segments): string
    {
        return implode(' and ', array_map(
            fn (array $segment): string => sprintf('%s%s contact(s) in "%s"', is_int($segment['contacts']) ? 'about ' : '', $segment['contacts'] ?? 'an unknown number of', $segment['name']),
            $segments
        ));
    }

    /**
     * Counts the contacts Mautic's broadcast job would send a segment email to with this start date.
     * EmailModel::getPendingLeads() counts with the date the email has now.
     *
     * @param Email                   $email     the segment email
     * @param \DateTimeInterface|null $startDate its start date once it is published
     *
     * @return int the number of contacts who have not got it yet
     */
    private function recipientCount(Email $email, ?\DateTimeInterface $startDate): int
    {
        return (int) $this->emails->getRepository()->getEmailPendingLeads(
            $email->getId(),
            $email->getRelatedEntityIds(),
            countOnly: true,
            sendStopDate: $email->getContinueSending() ? null : $startDate,
        );
    }

    /** @return list<array{id: int, name: string, published: bool}> campaigns with a step sending this email */
    private function campaignsUsing(Email $email): array
    {
        return $this->liveEffects->campaignsUsing($email);
    }

    private function url(Email $email): string
    {
        return rtrim((string) $this->parameters->get('site_url'), '/').'/s/emails/view/'.$email->getId();
    }
}
