<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tools;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Model\EmailModel;
use Mcp\Exception\ToolCallException;
use Mcp\Server\RequestContext;
use MauticPlugin\KopexaMcpBundle\Service\ConfirmationForm;
use MauticPlugin\KopexaMcpBundle\Service\EmailTopics;
use MauticPlugin\KopexaMcpBundle\Service\EmailLiveEffects;
use MauticPlugin\KopexaMcpBundle\Service\McpUserContext;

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
    private const EMAIL_CHANGED = 'Nothing was published: the email changed after the form was shown. Call publish_email again to show the user the new form.';

    public function __construct(
        private readonly McpUserContext $auth,
        private readonly EmailModel $emails,
        private readonly EmailTopics $topics,
        private readonly EmailLiveEffects $liveEffects,
        private readonly ConfirmationForm $form,
        private readonly CoreParametersHelper $parameters,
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

        $start = null;
        if (null !== $publishUp && '' !== trim($publishUp)) {
            if (!$publish) {
                throw new ToolCallException('publishUp only applies when publishing.');
            }
            try {
                $start = new \DateTime($publishUp, $this->timeZone($context));
            } catch (\Exception) {
                throw new ToolCallException(sprintf('publishUp "%s" is not a date and time (ISO 8601).', $publishUp));
            }
        }
        $formName = sprintf('publish_%d_%d_%s', $id, $email->getRevision(), $start?->getTimestamp() ?? 'no_date');
        if ($publish) {
            if (!$this->form->isAnswered($context)) {
                $this->requireLaterStart($email, $start);
            }
            $this->requireMarketingRules($email);
            $start ??= $this->defaultStart($email);
        }

        $result = [
            'id'           => $email->getId(),
            'name'         => $email->getName(),
            'type'         => 'list' === $email->getEmailType() ? 'segment' : 'template',
            'published'    => (bool) $email->getIsPublished(),
            'live_effects' => $this->effects($email, $publish, $start),
            'url'          => $this->url($email),
        ] + $this->topics->describe($email);

        if ($publish === (bool) $email->getIsPublished() && null === $start) {
            return ['message' => $publish ? 'Already published.' : 'Already unpublished.'] + $result;
        }
        if ($dryRun) {
            return ['dry_run' => true, 'message' => 'Dry run, nothing changed.'] + $result;
        }
        if ($publish) {
            if (!$this->form->isSupported($context)) {
                return ['message' => 'Nothing was published: this app cannot show the form that asks the user. The user can publish the email in Mautic, at "url".'] + $result;
            }
            if ($this->form->isOutdated($context, $formName)) {
                throw new ToolCallException(self::EMAIL_CHANGED);
            }
            if (!$this->form->isConfirmed($context, $formName, $this->formMessage($context, $email, $start, $result['live_effects']), 'Publish this email')) {
                return ['message' => 'Nothing was published: the user did not tick the box and send the form. Ask the user before you try again. The user can also publish the email in Mautic, at "url".'] + $result;
            }
            if ($email->getRevision() !== $this->savedRevision($id)) {
                throw new ToolCallException(self::EMAIL_CHANGED);
            }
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
     * start at least that many minutes later, so there is time to take it back.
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
            throw new ToolCallException(sprintf('On this Mautic instance, a segment email starts at least %d minutes after it is published. Set publishUp to a later time.', $noticeMinutes));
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

    /** @return array<string, mixed> */
    private function effects(Email $email, bool $publish, ?\DateTime $start): array
    {
        $campaigns = $this->campaignsUsing($email);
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
            $recipientCount = $this->recipientCount($email, $startDate);
            $newMembersNote = $email->getContinueSending() ? ', and later to new segment members.' : '. People who join its segments after the start do not get it.';

            return [
                'sends'      => true,
                'recipients' => $recipientCount,
                'segments'   => array_map(fn ($s): array => ['id' => (int) $s->getId(), 'name' => (string) $s->getName()], $email->getLists()->toArray()),
                'when'       => $startDate > new \DateTime() ? $startDate->format(DATE_ATOM) : 'with the next broadcast run (cron)',
                'note'       => sprintf('Publishing SENDS this email to %d contact(s), except Do-Not-Contact and contacts who switched its topic off%s', $recipientCount, $newMembersNote),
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
