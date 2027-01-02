<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Service;

use Doctrine\DBAL\Connection;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Model\EmailModel;
use Mcp\Exception\ToolCallException;
use Mcp\Server\RequestContext;

/**
 * Changes to LIVE emails (published or already sent). Drafts are changed
 * freely with mcp:write. On a live email, everything recipients get (content,
 * sender, segments, a changed or removed topic) applies to its next sends at
 * once, so it also needs the opt-in scope mcp:emails:publish; the tools report
 * live_effects (also in a dryRun). Only the internal name and adding a topic
 * to an email without one (that only narrows its recipients) need no more.
 * With the parameter kopexa_mcp_live_email_edits off, live emails and emails
 * of a published campaign do not change at all.
 */
class EmailLiveEffects
{
    /** Fields that change nothing for recipients. */
    private const SAFE_FIELDS = ['name'];

    public function __construct(
        private readonly EmailModel $emails,
        private readonly Connection $connection,
        private readonly McpUserContext $auth,
        private readonly CoreParametersHelper $parameters,
        private readonly ContactPrivacy $privacy,
    ) {
    }

    public function isLive(Email $email): bool
    {
        return (bool) $email->getIsPublished() || $email->getSentCount(true) > 0;
    }

    /**
     * Rejects a change to a live email, or to one of a published campaign, when the parameter kopexa_mcp_live_email_edits
     * is off, and says how to change it. Call before anything else looks at the change.
     *
     * @param Email $email the email to change
     *
     * @throws ToolCallException when the email is published, was already sent or is part of a published campaign
     */
    public function requireEditable(Email $email): void
    {
        if ($this->parameters->get('kopexa_mcp_live_email_edits', true)) {
            return;
        }
        $publishedCampaigns = array_filter($this->campaignsUsing($email), fn (array $campaign): bool => $campaign['published']);
        $isSent             = $email->getSentCount(true) > 0;
        if ($isSent || [] !== $publishedCampaigns) {
            throw new ToolCallException(sprintf(
                'Nothing was changed: the email %s. On this Mautic instance, only a person can change it, in Mautic: %s/s/emails/view/%d',
                $isSent ? 'was already sent' : 'is part of a published campaign',
                rtrim((string) $this->parameters->get('site_url'), '/'),
                $email->getId()
            ));
        }
        if ($email->getIsPublished()) {
            throw new ToolCallException('Nothing was changed: the email is published. Ask the user if you should unpublish it (publish_email with publish: false), change it and publish it again. Published again without publishUp, it keeps its start date, and the user confirms the new version in the form.');
        }
    }

    /**
     * Checks the scope for changing $fields of a live email and returns its live_effects (null for drafts).
     * Call before applying the changes.
     *
     * @param list<string> $fields changed fields; "topic" only if it changes or removes an existing topic
     *
     * @return array<string, mixed>|null
     */
    public function guard(RequestContext $context, Email $email, array $fields): ?array
    {
        if (!$this->isLive($email)) {
            return null;
        }
        $live = array_values(array_diff($fields, self::SAFE_FIELDS));
        if ([] !== $live && !$this->auth->hasScope($context, McpScopes::EMAILS_PUBLISH)) {
            throw new ToolCallException(sprintf(
                'The email is %s: changing %s applies to its recipients at once. That needs the scope mcp:emails:publish (call with dryRun first and show the user live_effects), or change it in Mautic.',
                $email->getIsPublished() ? 'published' : 'already sent',
                implode(', ', $live)
            ));
        }

        return $this->effects($context, $email, $live);
    }

    /**
     * Returns what a change of a live email does.
     *
     * @param RequestContext $context the request
     * @param Email          $email   the email
     * @param list<string>   $fields  the changed fields that recipients notice
     *
     * @return array<string, mixed> the live_effects
     */
    private function effects(RequestContext $context, Email $email, array $fields): array
    {
        $sent      = (int) $email->getSentCount(true);
        $campaigns = $this->campaignsUsing($email);
        $out       = [
            'live'          => [] !== $fields,
            'live_fields'   => $fields,
            'already_sent'  => $sent,
            'campaigns'     => $campaigns,
        ];
        if ([] === $fields) {
            return $out + ['note' => 'Nothing recipients see changes.'];
        }
        if (!$email->getIsPublished()) {
            return $out + ['note' => sprintf('Unpublished: nothing is sent now; the changes apply once it is published again. The %d contact(s) who got it keep their version.', $sent)];
        }
        if ('list' === $email->getEmailType()) {
            $pending = $this->privacy->visibleCount($context, (int) $this->emails->getPendingLeads($email, null, true));

            return $out + [
                'pending_recipients' => $pending,
                'note'               => sprintf('Published segment email: %s contact(s) who have not got it yet receive the NEW version with the next broadcast run. The %d who got it keep theirs; its statistics now mix both versions.', $pending, $sent),
            ];
        }
        $running = array_filter($campaigns, fn (array $c): bool => $c['published']);

        return $out + ['note' => [] === $running
            ? 'Published template email, used by no running campaign: forms that use it send the new version.'
            : 'Running campaigns that use it send the NEW version to contacts reaching that step from now on.'];
    }

    /** @return list<array{id: int, name: string, published: bool}> campaigns with a step sending this email */
    public function campaignsUsing(Email $email): array
    {
        $prefix = defined('MAUTIC_TABLE_PREFIX') ? (string) MAUTIC_TABLE_PREFIX : '';
        $rows   = $this->connection->fetchAllAssociative(
            "SELECT DISTINCT c.id, c.name, c.is_published FROM {$prefix}campaign_events e JOIN {$prefix}campaigns c ON c.id = e.campaign_id
             WHERE e.channel = 'email' AND e.channel_id = ? AND e.deleted IS NULL ORDER BY c.id",
            [(int) $email->getId()]
        );

        return array_map(fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'published' => (bool) $r['is_published']], $rows);
    }
}
