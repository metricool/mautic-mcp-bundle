<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Service;

use Mautic\CoreBundle\Helper\CoreParametersHelper;

/**
 * The tools by group. The parameter kopexa_mcp_tool_groups lists the groups
 * this Mautic offers, the others are off for everybody, whatever their role.
 * An empty list offers all groups. Of the offered groups, a user gets the ones
 * ticked in the Mautic role (McpPermissions).
 */
final class ToolGroups
{
    /** The tools of each group. Tools for contacts and companies are in "contacts". A user without that group sees and changes none with the other tools. */
    private const TOOLS = [
        'emails'    => ['list_emails', 'get_email', 'list_email_topics', 'get_email_stats', 'list_email_layouts', 'create_email_from_layout', 'update_email_layout', 'create_email_draft', 'update_email', 'send_test_email', 'publish_email', 'delete_email'],
        'segments'  => ['list_segments', 'list_segment_filter_fields', 'create_segment', 'update_segment'],
        'contacts'  => ['search_contacts', 'get_contact', 'get_contact_activity', 'list_contact_fields', 'create_contact_field', 'upsert_contacts', 'add_contacts_to_segment', 'remove_contacts_from_segment', 'adjust_contact_points', 'set_contact_stage', 'search_companies', 'get_company', 'upsert_companies', 'add_contacts_to_company', 'remove_contacts_from_company'],
        'campaigns' => ['list_campaigns', 'get_campaign', 'list_campaign_step_types', 'describe_campaign_step_type', 'create_campaign_draft', 'update_campaign_draft', 'set_campaign_steps', 'update_campaign_step', 'add_campaign_step', 'remove_campaign_step'],
        'points'    => ['list_point_groups', 'create_point_group', 'update_point_group', 'list_point_action_types', 'describe_point_action_type', 'list_point_actions', 'create_point_action', 'update_point_action', 'list_point_trigger_event_types', 'describe_point_trigger_event_type', 'list_point_triggers', 'create_point_trigger', 'update_point_trigger'],
        'stages'    => ['list_stages', 'create_stage', 'update_stage'],
        'projects'  => ['list_projects', 'get_project', 'create_project', 'update_project', 'add_to_project', 'remove_from_project'],
    ];

    /**
     * Takes Mautic's parameters.
     *
     * @param CoreParametersHelper $parameters the parameters of this Mautic
     */
    public function __construct(private readonly CoreParametersHelper $parameters)
    {
    }

    /**
     * Returns the group of a tool.
     *
     * @param string $tool the name of the tool
     *
     * @return string the name of the group
     *
     * @throws \LogicException when the tool has no group
     */
    public function toolGroup(string $tool): string
    {
        foreach (self::TOOLS as $group => $tools) {
            if (in_array($tool, $tools, true)) {
                return $group;
            }
        }

        throw new \LogicException(sprintf('The tool "%s" has no group.', $tool));
    }

    /**
     * Tells whether this Mautic offers a group.
     *
     * @param string $group the name of the group
     *
     * @return bool true when it is on
     */
    public function isGroupEnabled(string $group): bool
    {
        return !in_array($group, $this->disabledGroups(), true);
    }

    /**
     * Returns the groups this Mautic does not offer.
     *
     * @return list<string> their names
     */
    public function disabledGroups(): array
    {
        $enabledGroups = $this->parameters->get('kopexa_mcp_tool_groups', []);

        return [] === $enabledGroups ? [] : array_values(array_diff(array_keys(self::TOOLS), $enabledGroups));
    }
}
